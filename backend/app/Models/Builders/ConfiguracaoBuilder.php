<?php

namespace App\Models\Builders;

use Illuminate\Database\Eloquent\Builder;

/**
 * O Builder padrão do Eloquent::value() devolve o valor bruto do banco (ignora
 * accessors). Aqui hidratamos o model para que a descriptografia dos tokens
 * funcione em todo `Configuracao::where(...)->value('valor')` do projeto.
 */
class ConfiguracaoBuilder extends Builder
{
    public function value($column)
    {
        $registro = $this->first(['chave', $column]);

        return $registro ? $registro->{$column} : null;
    }

    /**
     * Idem para pluck(): garante a descriptografia (o accessor depende da coluna "chave").
     */
    public function pluck($column, $key = null)
    {
        $colunas = array_values(array_unique(array_filter(['chave', $column, $key])));

        return $this->get($colunas)->pluck($column, $key);
    }
}
