<?php

use App\Models\Configuracao;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Criptografa (com a APP_KEY) os tokens que ainda estão em texto puro.
     * Idempotente: valores já criptografados ou vazios são ignorados.
     */
    public function up(): void
    {
        $linhas = DB::table('configuracoes')
            ->whereIn('chave', Configuracao::CHAVES_SENSIVEIS)
            ->get(['chave', 'valor']);

        foreach ($linhas as $linha) {
            $valor = (string) $linha->valor;
            if ($valor === '' || str_starts_with($valor, Configuracao::PREFIXO_CRIPTO)) {
                continue;
            }

            DB::table('configuracoes')
                ->where('chave', $linha->chave)
                ->update(['valor' => Configuracao::criptografar($valor)]);
        }
    }

    /**
     * Reverte para texto puro (exige a mesma APP_KEY).
     */
    public function down(): void
    {
        $linhas = DB::table('configuracoes')
            ->whereIn('chave', Configuracao::CHAVES_SENSIVEIS)
            ->get(['chave', 'valor']);

        foreach ($linhas as $linha) {
            $valor = (string) $linha->valor;
            if (! str_starts_with($valor, Configuracao::PREFIXO_CRIPTO)) {
                continue;
            }

            DB::table('configuracoes')
                ->where('chave', $linha->chave)
                ->update(['valor' => (string) Configuracao::descriptografar($valor)]);
        }
    }
};
