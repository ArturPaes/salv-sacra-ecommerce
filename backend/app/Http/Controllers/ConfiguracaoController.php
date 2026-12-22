<?php

namespace App\Http\Controllers;

use App\Models\Configuracao;
use App\Services\DemoSandboxService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class ConfiguracaoController extends Controller
{
    /**
     * Retorna todas as configurações para a administração, organizadas por chave e grupo.
     */
    public function index(): JsonResponse
    {
        $configs = Configuracao::all()->pluck('valor', 'chave');

        if (DemoSandboxService::isDemo()) {
            $overrides = DemoSandboxService::getDemoConfigOverrides();
            $chavesProtegidas = [
                'mercadopago_access_token',
                'mercadopago_public_key',
                'melhor_envio_token',
                'melhor_envio_sandbox_token',
                'cartao_gateway_modo',
            ];
            foreach ($chavesProtegidas as $chave) {
                if (isset($overrides[$chave])) {
                    $configs[$chave] = $overrides[$chave]['valor'];
                }
            }
        }

        return response()
            ->json($this->mascararSegredos($configs))
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate');
    }

    /**
     * Substitui os segredos por uma máscara (••••••••abcd) antes de enviar ao navegador.
     */
    private function mascararSegredos($configs)
    {
        $configs = collect($configs);

        foreach (Configuracao::CHAVES_SENSIVEIS as $chave) {
            if ($configs->has($chave)) {
                $configs[$chave] = Configuracao::mascarar($configs[$chave]);
            }
        }

        return $configs;
    }

    /**
     * Retorna apenas configurações públicas necessárias para a vitrine (banner, contatos, etc.).
     */
    public function publicas(): JsonResponse
    {
        $isDemo = DemoSandboxService::isDemo();

        $chavesPublicas = [
            'nome_loja',
            'slogan_loja',
            'frete_gratis_minimo',
            'aviso_topo_texto',
            'aviso_topo_ativo',
            'pix_desconto_pct',
            'mercadopago_public_key',
            'cartao_parcelas_max',
            'cartao_parcela_minima',
            'cartao_gateway_modo',
            'contato_email',
            'contato_telefone',
            'contato_whatsapp',
            'contato_endereco',
            'instagram_url',
            'carrossel_slides',
        ];

        $configs = Configuracao::whereIn('chave', $chavesPublicas)
            ->pluck('valor', 'chave')
            ->toArray();

        if ($isDemo) {
            $overrides = DemoSandboxService::getDemoConfigOverrides();
            foreach (['mercadopago_public_key', 'cartao_gateway_modo'] as $chave) {
                if (isset($overrides[$chave])) {
                    $configs[$chave] = $overrides[$chave]['valor'];
                }
            }
        }

        $appUrl = rtrim((string) config('app.url', 'http://localhost:8000'), '/');
        if (! empty($configs['carrossel_slides']) && $appUrl !== '' && ! str_contains($appUrl, 'localhost:8000')) {
            $configs['carrossel_slides'] = preg_replace(
                '#https?:\\\\?/\\\\?/(localhost|127\.0\.0\.1):8000\\\\?/storage\\\\?/#i',
                $appUrl . '/storage/',
                (string) $configs['carrossel_slides']
            );
        }

        return response()
            ->json($configs)
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate');
    }

    /**
     * Atualiza um lote de configurações passadas como chave => valor.
     */
    public function updateBatch(Request $request): JsonResponse
    {
        $dados = $request->all();
        $isDemo = DemoSandboxService::isDemo();

        // 1. Valida todos os tokens enviados antes de gravar qualquer alteração.
        foreach ($dados as $chave => $valor) {
            $chaveStr = (string) $chave;
            if (! in_array($chaveStr, Configuracao::CHAVES_PERMITIDAS, true)) {
                continue;
            }
            if (! Configuracao::ehSensivel($chaveStr)) {
                continue;
            }

            $valorLimpo = trim((string) $valor);
            if ($valorLimpo === '' || str_starts_with($valorLimpo, Configuracao::MASCARA)) {
                continue;
            }

            $erro = Configuracao::validarFormatoSegredo($chaveStr, $valorLimpo, $isDemo);
            if ($erro !== null) {
                return response()->json(['message' => $erro, 'campo' => $chaveStr], 422);
            }
        }

        // 2. Persiste apenas chaves permitidas (ignorando máscaras/vazios em segredos).
        foreach ($dados as $chave => $valor) {
            if (! in_array((string) $chave, Configuracao::CHAVES_PERMITIDAS, true)) {
                continue;
            }

            if (Configuracao::ehSensivel((string) $chave)) {
                $valor = trim((string) $valor);
                if ($valor === '' || str_starts_with($valor, Configuracao::MASCARA)) {
                    continue;
                }
            }

            Configuracao::updateOrCreate(
                ['chave' => $chave],
                ['valor' => (string) $valor]
            );
        }

        $cacheKey = DemoSandboxService::isDemo()
            ? 'config_publicas:demo:' . DemoSandboxService::currentSessionId()
            : 'config_publicas:real';
        Cache::store('file')->forget($cacheKey);

        $todas = Configuracao::all()->pluck('valor', 'chave');

        return response()->json([
            'message' => 'Configurações atualizadas com sucesso.',
            'configuracoes' => $this->mascararSegredos($todas),
        ]);
    }
}
