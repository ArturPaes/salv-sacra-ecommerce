<?php

namespace App\Http\Controllers;

use App\Models\Configuracao;
use App\Services\DemoSandboxService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class FreteController extends Controller
{
    /**
     * Calcula opções de frete reais baseadas no CEP de destino, peso/quantidade de itens e subtotal.
     * Suporta integração direta com API Melhor Envio (quando MELHOR_ENVIO_TOKEN está configurado)
     * e possui motor de cálculo nacional inteligente via ViaCEP + Tabela Tarifária dos Correios (PAC e SEDEX) partindo de Tubarão/SC.
     */
    public function calcular(Request $request): JsonResponse
    {
        $request->validate([
            'cep'        => ['required', 'string'],
            'subtotal'   => ['nullable', 'numeric', 'min:0'],
            'quantidade' => ['nullable', 'integer', 'min:1'],
        ]);

        $cepDestino = preg_replace('/\D/', '', $request->input('cep'));
        if (strlen($cepDestino) !== 8) {
            return response()->json(['message' => 'Informe um CEP válido com 8 dígitos.'], 422);
        }

        $subtotal   = (float) ($request->input('subtotal', 79.90));
        $quantidade = (int) ($request->input('quantidade', 1));

        if (DemoSandboxService::isDemo()) {
            $dadosCep = $this->deduzirUfPorFaixaCep($cepDestino);
            $uf = strtoupper($dadosCep['uf'] ?? 'SC');
            $cidade = (int) substr($cepDestino, 0, 3) === 887 ? 'Tubarão' : "{$uf} (Simulação Demo)";

            $freteGratisMinimo = (float) (Configuracao::where('chave', 'frete_gratis_minimo')->value('valor') ?: 0);
            $temFreteGratis = $freteGratisMinimo > 0 && $subtotal >= $freteGratisMinimo;

            $adicionalPeso = max(0, ($quantidade - 1) * 2.40);
            $tabela = $this->obterTarifaPorDestino($cepDestino, $uf, $cidade);

            $opcoes = [
                [
                    'id'             => 'sedex',
                    'nome'           => 'Correios SEDEX',
                    'transportadora' => 'Correios',
                    'dias_uteis'     => $tabela['sedex_dias'],
                    'prazo'          => $this->formatarPrevisaoEntrega($tabela['sedex_dias']),
                    'prazo_curto'    => "{$tabela['sedex_dias']} dias úteis",
                    'preco'          => round($tabela['sedex_base'] + ($adicionalPeso * 1.2), 2),
                ],
            ];

            $opcoes = $this->aplicarRegraFreteGratis($opcoes, $temFreteGratis);

            return response()->json([
                'cep'          => $cepDestino,
                'cidade'       => $cidade,
                'uf'           => $uf,
                'logradouro'   => 'Endereço simulado no Ambiente Demo',
                'bairro'       => 'Centro',
                'frete_gratis' => $temFreteGratis,
                'fonte'        => 'demo_sandbox',
                'opcoes'       => $opcoes,
            ]);
        }

        // 1. Consulta o CEP no ViaCEP para validar existência e identificar Cidade/UF real
        $dadosCep = null;
        try {
            $respCep = Http::withoutVerifying()->timeout(4)->get("https://viacep.com.br/ws/{$cepDestino}/json/");
            if ($respCep->successful() && ! $respCep->json('erro')) {
                $dadosCep = $respCep->json();
            } else {
                return response()->json(['message' => 'CEP não encontrado na base dos Correios.'], 404);
            }
        } catch (\Throwable $e) {
            // Caso o ViaCEP oscile, deduz a UF pela faixa inicial do CEP
            $dadosCep = $this->deduzirUfPorFaixaCep($cepDestino);
        }

        $uf     = strtoupper($dadosCep['uf'] ?? 'SC');
        $cidade = $dadosCep['localidade'] ?? '';

        // 2. Busca configurações de frete da loja (CEP de origem, ambiente e tokens)
        $configs = Configuracao::whereIn('chave', [
            'cep_origem',
            'melhor_envio_token',
            'melhor_envio_ambiente',
            'melhor_envio_sandbox_token',
        ])->pluck('valor', 'chave');

        $cepOrigem     = preg_replace('/\D/', '', $configs['cep_origem'] ?? config('services.frete.cep_origem') ?? '88702280') ?: '88702280';
        $ambienteFrete = $configs['melhor_envio_ambiente'] ?? config('services.melhor_envio.env');
        $isSandbox     = str_contains(strtolower((string) $ambienteFrete), 'sandbox');
        $tokenProducao = trim((string) ($configs['melhor_envio_token'] ?? config('services.melhor_envio.token') ?? ''));
        $tokenSandbox  = trim((string) ($configs['melhor_envio_sandbox_token'] ?? ''));

        // Frete grátis apenas via cupom promocional
        $temFreteGratis = false;

        // 3. Respeita o ambiente selecionado no painel (Sandbox usa token Sandbox; Produção usa
        // token Produção) e só recorre ao outro ambiente como contingência caso o principal falhe.
        $ordem = $isSandbox
            ? [
                ['token' => $tokenSandbox,  'sandbox' => true],
                ['token' => $tokenProducao, 'sandbox' => false],
            ]
            : [
                ['token' => $tokenProducao, 'sandbox' => false],
                ['token' => $tokenSandbox,  'sandbox' => true],
            ];

        $tentativas = array_values(array_filter($ordem, fn ($item) => $item['token'] !== ''));

        foreach ($tentativas as $tentativa) {
            $cotacoesApi = $this->cotarMelhorEnvio(
                $tentativa['token'],
                $cepOrigem,
                $cepDestino,
                $quantidade,
                $subtotal,
                $tentativa['sandbox']
            );

            if ($cotacoesApi !== null) {
                if (empty($cotacoesApi)) {
                    return response()->json(['message' => 'Nenhuma modalidade dos Correios atende este CEP no momento.', 'opcoes' => []], 422);
                }
                return response()->json([
                    'cep'          => $cepDestino,
                    'cidade'       => $cidade,
                    'uf'           => $uf,
                    'logradouro'   => $dadosCep['logradouro'] ?? '',
                    'bairro'       => $dadosCep['bairro'] ?? '',
                    'frete_gratis' => $temFreteGratis,
                    'fonte'        => 'melhor_envio_oficial',
                    'opcoes'       => $this->aplicarRegraFreteGratis($cotacoesApi, $temFreteGratis),
                ]);
            }
        }

        // 4. Contingência offline baseada em distância/UF/faixa de CEP (Origem: Tubarão/SC)
        $adicionalPeso = max(0, ($quantidade - 1) * 2.40);

        $tabela = $this->obterTarifaPorDestino($cepDestino, $uf, $cidade);

        $opcoes = [];
        if ($tabela['pac_base'] !== null) {
            $precoPac = round($tabela['pac_base'] + ($adicionalPeso * 0.8), 2);
            $diasPac  = (int) $tabela['pac_dias'];
            $opcoes[] = [
                'id'             => 'pac',
                'nome'           => 'Correios PAC',
                'transportadora' => 'Correios',
                'dias_uteis'     => $diasPac,
                'prazo'          => $this->formatarPrevisaoEntrega($diasPac),
                'prazo_curto'    => $diasPac === 1 ? '1 dia útil' : "{$diasPac} dias úteis",
                'preco'          => $precoPac,
            ];
        }

        $precoSedex = round($tabela['sedex_base'] + ($adicionalPeso * 1.2), 2);
        $diasSedex  = (int) $tabela['sedex_dias'];
        $opcoes[] = [
            'id'             => 'sedex',
            'nome'           => 'Correios SEDEX',
            'transportadora' => 'Correios',
            'dias_uteis'     => $diasSedex,
            'prazo'          => $this->formatarPrevisaoEntrega($diasSedex),
            'prazo_curto'    => $diasSedex === 1 ? '1 dia útil' : "{$diasSedex} dias úteis",
            'preco'          => $precoSedex,
        ];

        $opcoes = $this->aplicarRegraFreteGratis($opcoes, $temFreteGratis);

        return response()->json([
            'cep'          => $cepDestino,
            'cidade'       => $cidade,
            'uf'           => $uf,
            'logradouro'   => $dadosCep['logradouro'] ?? '',
            'bairro'       => $dadosCep['bairro'] ?? '',
            'frete_gratis' => $temFreteGratis,
            'opcoes'       => $opcoes,
        ]);
    }

    /**
     * Consulta real na API v2 do Melhor Envio quando o lojista configura seu Token.
     */
    private function cotarMelhorEnvio(string $token, string $cepOrigem, string $cepDestino, int $quantidade, float $subtotal, bool $isSandbox = false): ?array
    {
        try {
            $baseUrl = $isSandbox ? 'https://sandbox.melhorenvio.com.br' : 'https://www.melhorenvio.com.br';

            $response = Http::withoutVerifying()
                ->timeout(6)
                ->withHeaders([
                    'Accept'        => 'application/json',
                    'Content-Type'  => 'application/json',
                    'Authorization' => 'Bearer ' . trim($token),
                    'User-Agent'    => 'SalvSacraEcommerce (salvsacra2@gmail.com)',
                ])
                ->post("{$baseUrl}/api/v2/me/shipment/calculate", [
                    'from' => ['postal_code' => $cepOrigem],
                    'to'   => ['postal_code' => $cepDestino],
                    'package' => [
                        'height' => min(30, max(4, $quantidade * 3)),
                        'width'  => 22,
                        'length' => 28,
                        'weight' => round(max(0.3, $quantidade * 0.25), 2),
                    ],
                    'options' => [
                        // Seguro = valor real dos produtos (mesmo critério usado ao gerar a etiqueta)
                        'insurance_value' => max(1.00, round($subtotal, 2)),
                        'receipt'         => false,
                        'own_hand'        => false,
                    ],
                    'services' => '1,2', // Apenas Correios PAC (1) e SEDEX (2)
                ]);

            if (! $response->successful()) {
                return null;
            }

            $lista = $response->json();
            if (! is_array($lista)) {
                return null;
            }

            $opcoes = [];
            foreach ($lista as $item) {
                if (! empty($item['error']) || empty($item['price'])) {
                    continue;
                }
                $empresa = $item['company']['name'] ?? 'Transportadora';
                // Garante que apenas modalidades oficiais dos Correios sejam retornadas
                if (! str_contains(strtolower($empresa), 'correios')) {
                    continue;
                }
                $dias = (int) ($item['custom_delivery_time'] ?? $item['delivery_time'] ?? 5);
                // Para entregas locais na mesma faixa de CEP (ex.: SEDEX dentro de Tubarão 887xx),
                // a calculadora web do Melhor Envio exibe o prazo mínimo real (1 dia útil), enquanto
                // delivery_time vem com +1 dia de margem padrão.
                if (substr($cepOrigem, 0, 3) === substr($cepDestino, 0, 3)) {
                    $minRange = (int) ($item['custom_delivery_range']['min'] ?? $item['delivery_range']['min'] ?? 0);
                    if ($minRange > 0 && $minRange < $dias) {
                        $dias = $minRange;
                    }
                }
                $servico = $item['name'] ?? 'Envio';

                $opcoes[] = [
                    'id'             => strtolower(preg_replace('/[^a-zA-Z0-9]/', '_', $empresa . '_' . $servico)),
                    'nome'           => "{$empresa} {$servico}",
                    'transportadora' => $empresa,
                    'dias_uteis'     => $dias,
                    'prazo'          => $this->formatarPrevisaoEntrega($dias),
                    'prazo_curto'    => $dias === 1 ? '1 dia útil' : "{$dias} dias úteis",
                    'preco'          => round((float) ($item['custom_price'] ?? $item['price']), 2),
                ];
            }

            usort($opcoes, fn($a, $b) => $a['preco'] <=> $b['preco']);
            return array_slice($opcoes, 0, 2);
        } catch (\Throwable $e) {
            Log::warning('Fallback Melhor Envio: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Se o pedido atingiu o mínimo para frete grátis, adiciona/converte a modalidade econômica em Frete Grátis.
     */
    private function aplicarRegraFreteGratis(array $opcoes, bool $temFreteGratis): array
    {
        if (! $temFreteGratis || empty($opcoes)) {
            return $opcoes;
        }

        // Torna a primeira opção (econômica/PAC) gratuita
        $opcoes[0]['preco_original'] = $opcoes[0]['preco'];
        $opcoes[0]['preco'] = 0.00;
        $opcoes[0]['nome'] = $opcoes[0]['nome'] . ' (Frete Grátis)';
        $opcoes[0]['frete_gratis'] = true;

        return $opcoes;
    }

    /**
     * Calcula tarifa e prazo realista partindo de Tubarão/SC (88704-300).
     */
    private function obterTarifaPorDestino(string $cep, string $uf, string $cidade): array
    {
        $prefixo3 = (int) substr($cep, 0, 3);

        // 1. Tubarão e Região da AMUREL (88700-000 a 88799-999) — Correios operam apenas SEDEX neste trecho local
        if ($prefixo3 === 887) {
            return [
                'sedex_base'  => 10.57, 'sedex_dias'  => 1,
                'pac_base'    => null,  'pac_dias'    => null,
                'jadlog_base' => 14.90, 'jadlog_dias' => 2,
            ];
        }

        // 2. Restante de Santa Catarina (SC)
        if ($uf === 'SC') {
            return [
                'pac_base'    => 15.90, 'pac_dias'    => 3,
                'sedex_base'  => 19.80, 'sedex_dias'  => 2,
                'jadlog_base' => 17.50, 'jadlog_dias' => 2,
            ];
        }

        // 3. Região Sul (PR e RS)
        if (in_array($uf, ['PR', 'RS'])) {
            return [
                'pac_base'    => 19.90, 'pac_dias'    => 5,
                'sedex_base'  => 27.90, 'sedex_dias'  => 3,
                'jadlog_base' => 22.40, 'jadlog_dias' => 3,
            ];
        }

        // 4. Sudeste Próximo (SP)
        if ($uf === 'SP') {
            return [
                'pac_base'    => 22.90, 'pac_dias'    => 6,
                'sedex_base'  => 32.50, 'sedex_dias'  => 3,
                'jadlog_base' => 24.90, 'jadlog_dias' => 4,
            ];
        }

        // 5. Demais estados do Sudeste (RJ, MG, ES)
        if (in_array($uf, ['RJ', 'MG', 'ES'])) {
            return [
                'pac_base'    => 25.90, 'pac_dias'    => 7,
                'sedex_base'  => 38.90, 'sedex_dias'  => 4,
                'jadlog_base' => 28.50, 'jadlog_dias' => 5,
            ];
        }

        // 6. Centro-Oeste (DF, GO, MS, MT)
        if (in_array($uf, ['DF', 'GO', 'MS', 'MT'])) {
            return [
                'pac_base'    => 29.90, 'pac_dias'    => 8,
                'sedex_base'  => 46.90, 'sedex_dias'  => 4,
                'jadlog_base' => 33.90, 'jadlog_dias' => 6,
            ];
        }

        // 7. Nordeste (BA, PE, CE, RN, PB, AL, SE, MA, PI)
        if (in_array($uf, ['BA', 'PE', 'CE', 'RN', 'PB', 'AL', 'SE', 'MA', 'PI'])) {
            return [
                'pac_base'    => 36.90, 'pac_dias'    => 10,
                'sedex_base'  => 58.90, 'sedex_dias'  => 5,
                'jadlog_base' => 42.90, 'jadlog_dias' => 7,
            ];
        }

        // 8. Norte (AM, PA, TO, RO, AC, AP, RR)
        return [
            'pac_base'    => 44.90, 'pac_dias'    => 12,
            'sedex_base'  => 69.90, 'sedex_dias'  => 6,
            'jadlog_base' => 51.90, 'jadlog_dias' => 9,
        ];
    }

    /**
     * Formata a data estimada somando apenas dias úteis a partir de hoje.
     */
    private function formatarPrevisaoEntrega(int $diasUteis): string
    {
        $data = Carbon::now();
        $adicionados = 0;

        while ($adicionados < $diasUteis) {
            $data->addDay();
            if (! $data->isWeekend()) {
                $adicionados++;
            }
        }

        $diasSemana = [
            0 => 'domingo',
            1 => 'segunda-feira',
            2 => 'terça-feira',
            3 => 'quarta-feira',
            4 => 'quinta-feira',
            5 => 'sexta-feira',
            6 => 'sábado',
        ];

        $nomeDia = $diasSemana[$data->dayOfWeek] ?? '';
        $diaMes = $data->format('d/m');

        return "Chega {$nomeDia} {$diaMes} ({$diasUteis} " . ($diasUteis === 1 ? 'dia útil' : 'dias úteis') . ")";
    }

    /**
     * Deduz UF pela faixa postal caso o ViaCEP esteja indisponível.
     */
    private function deduzirUfPorFaixaCep(string $cep): array
    {
        $faixa2 = (int) substr($cep, 0, 2);
        $uf = match (true) {
            $faixa2 >= 1 && $faixa2 <= 19 => 'SP',
            $faixa2 >= 20 && $faixa2 <= 28 => 'RJ',
            $faixa2 === 29 => 'ES',
            $faixa2 >= 30 && $faixa2 <= 39 => 'MG',
            $faixa2 >= 40 && $faixa2 <= 48 => 'BA',
            $faixa2 === 49 => 'SE',
            $faixa2 >= 50 && $faixa2 <= 56 => 'PE',
            $faixa2 === 57 => 'AL',
            $faixa2 === 58 => 'PB',
            $faixa2 === 59 => 'RN',
            $faixa2 >= 60 && $faixa2 <= 63 => 'CE',
            $faixa2 === 64 => 'PI',
            $faixa2 === 65 => 'MA',
            $faixa2 >= 66 && $faixa2 <= 68 => 'PA',
            $faixa2 === 69 => 'AM',
            $faixa2 >= 70 && $faixa2 <= 73 => 'DF',
            $faixa2 >= 74 && $faixa2 <= 76 => 'GO',
            $faixa2 === 77 => 'TO',
            $faixa2 === 78 => 'MT',
            $faixa2 === 79 => 'MS',
            $faixa2 >= 80 && $faixa2 <= 87 => 'PR',
            $faixa2 >= 88 && $faixa2 <= 89 => 'SC',
            $faixa2 >= 90 && $faixa2 <= 99 => 'RS',
            default => 'SC',
        };

        return ['uf' => $uf, 'localidade' => ''];
    }
}
