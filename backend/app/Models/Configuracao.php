<?php

namespace App\Models;

use App\Models\Builders\ConfiguracaoBuilder;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

class Configuracao extends Model
{
    protected $table = 'configuracoes';
    protected $primaryKey = 'chave';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'chave',
        'valor',
        'grupo',
        'descricao',
    ];

    /** Prefixo que identifica valores criptografados no banco. */
    public const PREFIXO_CRIPTO = 'enc:';

    /** Prefixo da máscara exibida no painel (nunca é gravado). */
    public const MASCARA = '••••••••';

    /** Chaves cujo valor é um segredo e deve ser criptografado em repouso. */
    public const CHAVES_SENSIVEIS = [
        'mercadopago_access_token',
        'melhor_envio_token',
        'melhor_envio_sandbox_token',
    ];

    /** Únicas chaves que o painel admin pode gravar via updateBatch. */
    public const CHAVES_PERMITIDAS = [
        'aviso_topo_ativo',
        'aviso_topo_texto',
        'carrossel_slides',
        'cartao_gateway_modo',
        'cartao_parcela_minima',
        'cartao_parcelas_max',
        'cep_origem',
        'contato_email',
        'contato_endereco',
        'contato_telefone',
        'contato_whatsapp',
        'frete_gratis_minimo',
        'instagram_url',
        'melhor_envio_ambiente',
        'melhor_envio_sandbox_token',
        'melhor_envio_token',
        'mercadopago_access_token',
        'mercadopago_public_key',
        'nome_loja',
        'pix_beneficiario',
        'pix_chave',
        'pix_cidade',
        'pix_desconto_pct',
        'slogan_loja',
    ];

    public static function ehSensivel(?string $chave): bool
    {
        return $chave !== null && in_array($chave, self::CHAVES_SENSIVEIS, true);
    }

    /**
     * Valida o formato estrutural de um segredo antes de sobrescrevê-lo no banco,
     * impedindo que autofill de senhas do navegador corrompa tokens de integração.
     * Retorna null quando válido ou a mensagem de erro amigável quando inválido.
     */
    public static function validarFormatoSegredo(string $chave, string $valor, bool $isDemo = false): ?string
    {
        if ($isDemo && str_starts_with($valor, 'DEMO-')) {
            return null;
        }

        if ($chave === 'mercadopago_access_token') {
            if (! preg_match('/^(APP_USR|TEST)-[A-Za-z0-9_-]{22,}$/', $valor)) {
                return 'O Access Token do Mercado Pago informado é inválido (deve começar com APP_USR- ou TEST-). Verifique se o navegador não preencheu sua senha automaticamente.';
            }
        }

        if (in_array($chave, ['melhor_envio_token', 'melhor_envio_sandbox_token'], true)) {
            if (! preg_match('/^eyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $valor)) {
                return 'O Token do Melhor Envio informado é inválido (deve ser um token JWT iniciado por eyJ...). Verifique se o navegador não preencheu sua senha automaticamente.';
            }
        }

        return null;
    }

    public function newEloquentBuilder($query): ConfiguracaoBuilder
    {
        return new ConfiguracaoBuilder($query);
    }

    /**
     * Descriptografa de forma tolerante: valores antigos em texto puro continuam
     * funcionando até a migration rodar.
     */
    public static function descriptografar(?string $valor): ?string
    {
        if ($valor === null || ! str_starts_with($valor, self::PREFIXO_CRIPTO)) {
            return $valor;
        }

        try {
            return Crypt::decryptString(substr($valor, strlen(self::PREFIXO_CRIPTO)));
        } catch (DecryptException) {
            return null; // APP_KEY diferente: trata como não configurado
        }
    }

    public static function criptografar(?string $valor): ?string
    {
        if ($valor === null || $valor === '' || str_starts_with($valor, self::PREFIXO_CRIPTO)) {
            return $valor;
        }

        return self::PREFIXO_CRIPTO . Crypt::encryptString($valor);
    }

    /** Máscara para exibição: ••••••••abcd (ou vazio se não configurado). */
    public static function mascarar(?string $valor): string
    {
        $valor = (string) $valor;
        if ($valor === '') {
            return '';
        }

        return self::MASCARA . substr($valor, -4);
    }

    public function getValorAttribute($valor)
    {
        return static::ehSensivel($this->attributes['chave'] ?? null)
            ? static::descriptografar($valor)
            : $valor;
    }

    public function setValorAttribute($valor): void
    {
        $this->attributes['valor'] = static::ehSensivel($this->attributes['chave'] ?? null)
            ? static::criptografar($valor === null ? null : (string) $valor)
            : $valor;
    }

    /**
     * Retorna o valor de uma chave ou o padrão.
     */
    public static function get(string $chave, $default = null)
    {
        $registro = static::find($chave);
        return $registro ? $registro->valor : $default;
    }

    /**
     * Define ou atualiza uma configuração.
     */
    public static function set(string $chave, $valor, string $grupo = 'geral', ?string $descricao = null)
    {
        return static::updateOrCreate(
            ['chave' => $chave],
            [
                'valor' => $valor,
                'grupo' => $grupo,
                'descricao' => $descricao,
            ]
        );
    }
}
