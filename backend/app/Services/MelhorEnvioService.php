<?php

namespace App\Services;

use App\Models\Configuracao;
use App\Models\Pedido;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class MelhorEnvioService
{
    /**
     * Identifica se está operando em sandbox ou produção.
     */
    public function getAmbiente(): string
    {
        $amb = Configuracao::where('chave', 'melhor_envio_ambiente')->value('valor')
            ?: config('services.melhor_envio.env');
        return str_contains(strtolower($amb), 'sandbox') ? 'sandbox' : 'production';
    }

    /**
     * URL base da API do Melhor Envio (produção ou sandbox).
     */
    public function getBaseUrl(): string
    {
        return $this->getAmbiente() === 'sandbox'
            ? 'https://sandbox.melhorenvio.com.br'
            : 'https://www.melhorenvio.com.br';
    }

    /**
     * Obtém o URL do painel/carrinho web do Melhor Envio conforme ambiente ativo.
     */
    public function getCartWebUrl(): string
    {
        return $this->getAmbiente() === 'sandbox'
            ? 'https://sandbox.melhorenvio.com.br/carrinho'
            : 'https://app.melhorenvio.com.br/carrinho';
    }

    /**
     * Obtém o token de acesso da loja conforme o ambiente ativo.
     */
    public function getToken(): ?string
    {
        if ($this->getAmbiente() === 'sandbox') {
            $sandboxToken = Configuracao::where('chave', 'melhor_envio_sandbox_token')->value('valor');
            if (!empty($sandboxToken)) return $sandboxToken;
        }

        return Configuracao::where('chave', 'melhor_envio_token')->value('valor')
            ?: config('services.melhor_envio.token');
    }

    /**
     * Envia o pedido diretamente para o Carrinho do Melhor Envio via API v2.
     * Assim, o administrador só precisa entrar no site do Melhor Envio para pagar e imprimir,
     * sem precisar digitar dados de destinatário, endereço ou medidas manualmente.
     */
    public function inserirNoCarrinho(Pedido $pedido, ?string $cpfSobrescrito = null): array
    {
        if (DemoSandboxService::isDemo()) {
            $cpfInformado = preg_replace('/\D/', '', $cpfSobrescrito ?: ($pedido->user?->cpf ?? ''));
            $cpfDestinatario = strlen($cpfInformado) === 11 ? $cpfInformado : '52998224725';

            if ($pedido->user && empty($pedido->user->cpf)) {
                try {
                    $pedido->user->update(['cpf' => $cpfDestinatario]);
                } catch (\Throwable) {
                }
            }

            $shipmentId = 'DEMO-ME-' . strtoupper(Str::random(8));
            $protocol = 'DEMO-ORD-' . random_int(100000, 999999);
            $codigoRastreio = $pedido->codigo_rastreio ?: ('SS' . random_int(100000000, 999999999) . 'BR');

            $pedido->update([
                'melhor_envio_id' => $shipmentId,
                'codigo_rastreio'  => $codigoRastreio,
                'status'           => 'Em separação',
            ]);

            if ($pedido->user_id) {
                NotificacaoService::notificarCliente(
                    $pedido->user_id,
                    'pedido',
                    "Atualização no Pedido #{$pedido->id}: Em separação",
                    "Etiqueta gerada na simulação Demo! Código de rastreio: {$codigoRastreio}.",
                    "/minha-conta?aba=pedidos&pedido={$pedido->id}",
                    $pedido->id
                );
            }

            return [
                'sucesso'         => true,
                'demo_simulado'   => true,
                'mensagem'        => 'Etiqueta gerada com sucesso no Ambiente Demo! Código de rastreio simulado atribuído.',
                'melhor_envio_id' => $shipmentId,
                'protocol'        => $protocol,
                'codigo_rastreio' => $codigoRastreio,
                'etiqueta_url'    => "#demo-etiqueta-{$shipmentId}",
                'link_carrinho'   => "#demo-etiqueta-{$shipmentId}",
            ];
        }

        $token = $this->getToken();
        if (empty($token)) {
            return [
                'sucesso'  => false,
                'mensagem' => 'Token do Melhor Envio não configurado no painel da loja.',
            ];
        }

        $cpfDestinatario = preg_replace('/\D/', '', $cpfSobrescrito ?: ($pedido->user?->cpf ?? ''));
        if (strlen($cpfDestinatario) !== 11) {
            return [
                'sucesso'  => false,
                'mensagem' => 'O cliente não possui um CPF válido de 11 dígitos cadastrado. Verifique ou informe o CPF do cliente.',
            ];
        }

        // Se veio CPF informado e o cliente ainda não possuía no banco, salva no perfil dele
        if ($pedido->user && (empty($pedido->user->cpf) || $pedido->user->cpf !== $cpfDestinatario)) {
            try {
                $pedido->user->update(['cpf' => $cpfDestinatario]);
            } catch (\Throwable $e) {
                Log::warning('Não foi possível salvar CPF no usuário: ' . $e->getMessage());
            }
        }

        $pedido->loadMissing('itens.variacao.produto');

        $qtdTotal = $pedido->itens->sum('quantidade') ?: 1;
        $valorTotal = max(1.00, (float) $pedido->valor_total);
        $valorFrete = (float) ($pedido->valor_frete_pago ?? $pedido->valor_frete ?? 0);

        // Seguro = subtotal bruto dos produtos (mesmo valor enviado na cotação do checkout,
        // sem abater cupons ou vales-compra para manter o preço da etiqueta idêntico e cobrir o valor real da peça)
        $subtotalItens = (float) $pedido->itens->sum(
            fn ($item) => (float) $item->preco_unitario * (int) $item->quantidade
        );
        $baseSeguro  = $subtotalItens > 0 ? $subtotalItens : ($valorTotal - $valorFrete);
        $valorSeguro = round(max(1.00, $baseSeguro), 2);

        $cepOrigem = preg_replace(
            '/\D/',
            '',
            Configuracao::where('chave', 'cep_origem')->value('valor')
                ?: config('services.frete.cep_origem')
                ?: '88702280'
        ) ?: '88702280';

        $productsPayload = $subtotalItens >= 1.00 && $pedido->itens->isNotEmpty()
            ? $pedido->itens->map(fn ($item) => [
                'name'          => $item->variacao?->produto?->nome ?: 'Camiseta Religiosa Salv Sacra',
                'quantity'      => max(1, (int) $item->quantidade),
                'unitary_value' => round((float) $item->preco_unitario, 2),
            ])->values()->all()
            : [
                [
                    'name'          => 'Camiseta Religiosa Salv Sacra',
                    'quantity'      => $qtdTotal,
                    'unitary_value' => ceil(($valorSeguro / $qtdTotal) * 100) / 100,
                ],
            ];

        // Identifica a modalidade: 2 = Correios SEDEX, 1 = Correios PAC
        $tipoFrete = strtolower($pedido->tipo_frete ?? '');
        $serviceId = str_contains($tipoFrete, 'sedex') ? 2 : 1;

        // Dimensões estimadas para camisetas (máximo 30cm altura para múltiplos itens)
        $alturaCm = min(30, max(4, $qtdTotal * 3));
        $pesoKg   = round(max(0.3, $qtdTotal * 0.25), 2);

        $payload = [
            'service' => $serviceId,
            'agency'  => null,
            'from'    => [
                'name'        => 'SALV SACRA ECOMMERCE',
                'phone'       => '48991234567',
                'email'       => 'salvsacra2@gmail.com',
                'document'    => '08459623963',
                'address'     => 'Rua Manoel Antunes Corrêa',
                'complement'  => '',
                'number'      => '2171',
                'district'    => 'Oficinas',
                'city'        => 'Tubarão',
                'country_id'  => 'BR',
                'postal_code' => $cepOrigem,
                'state_abbr'  => 'SC',
                'note'        => '',
            ],
            'to'      => [
                'name'        => trim($pedido->user?->name ?: 'Cliente Salv Sacra'),
                'phone'       => preg_replace('/\D/', '', $pedido->telefone ?: $pedido->user?->telefone ?: '48999998888'),
                'email'       => trim($pedido->email_contato ?: $pedido->user?->email ?: 'cliente@salvsacra.com'),
                'document'    => $cpfDestinatario,
                'address'     => trim($pedido->logradouro ?: 'Rua Principal'),
                'complement'  => trim($pedido->complemento ?: ''),
                'number'      => trim($pedido->numero ?: 'S/N'),
                'district'    => trim($pedido->bairro ?: 'Centro'),
                'city'        => trim($pedido->cidade ?: 'Tubarão'),
                'country_id'  => 'BR',
                'postal_code' => preg_replace('/\D/', '', $pedido->cep),
                'state_abbr'  => strtoupper(trim($pedido->estado ?: 'SC')),
                'note'        => '',
            ],
            'products' => $productsPayload,
            'volumes' => [
                [
                    'height' => $alturaCm,
                    'width'  => 22,
                    'length' => 28,
                    'weight' => $pesoKg,
                ],
            ],
            'options' => [
                'insurance_value' => $valorSeguro,
                'receipt'         => false,
                'own_hand'        => false,
                'reverse'         => false,
                'non_commercial'  => true,
                'platform'        => 'Salv Sacra Ecommerce',
            ],
        ];

        try {
            $response = Http::withoutVerifying()
                ->withHeaders([
                    'Accept'        => 'application/json',
                    'Content-Type'  => 'application/json',
                    'Authorization' => 'Bearer ' . trim($token),
                    'User-Agent'    => 'SalvSacraEcommerce (salvsacra2@gmail.com)',
                ])
                ->timeout(10)
                ->post("{$this->getBaseUrl()}/api/v2/me/cart", $payload);

            if ($response->successful()) {
                $data = $response->json();
                $shipmentId = $data['id'] ?? null;
                $protocol   = $data['protocol'] ?? '';

                if ($shipmentId) {
                    $statusAnterior = $pedido->status;
                    $pedido->update([
                        'melhor_envio_id' => $shipmentId,
                        'status'          => 'Em separação', // Mantém Em separação enquanto embala
                    ]);

                    if ($statusAnterior !== 'Em separação') {
                        try {
                            $destinatario = $pedido->email_contato ?: $pedido->user?->email;
                            if ($destinatario) {
                                \Illuminate\Support\Facades\Mail::to($destinatario)->send(new \App\Mail\StatusPedidoMail($pedido->fresh()->load('user')));
                            }
                        } catch (\Throwable $e) {
                            Log::error('Erro ao enviar e-mail de status Em separação: ' . $e->getMessage());
                        }

                        if ($pedido->user_id) {
                            \App\Services\NotificacaoService::notificarCliente(
                                $pedido->user_id,
                                'pedido',
                                "Atualização no Pedido #{$pedido->id}: Em separação",
                                "Seu pedido entrou em separação e conferência no nosso ateliê.",
                                "/minha-conta?aba=pedidos&pedido={$pedido->id}",
                                $pedido->id
                            );
                        }
                    }
                }

                return [
                    'sucesso'         => true,
                    'mensagem'        => 'Pedido inserido no carrinho do Melhor Envio com sucesso! O pacote já está pronto para pagamento e impressão.',
                    'melhor_envio_id' => $shipmentId,
                    'protocol'        => $protocol,
                    'link_carrinho'   => $this->getCartWebUrl(),
                ];
            }

            $erro = $response->json('message') ?? $response->json('error') ?? 'Erro ao conectar com o Melhor Envio.';
            Log::warning('Erro ao inserir no carrinho do Melhor Envio: ', [
                'pedido'   => $pedido->id,
                'service'  => $serviceId,
                'status'   => $response->status(),
                'resposta' => $response->json() ?: $response->body(),
                'cep_de'   => $payload['from']['postal_code'],
                'cep_para' => $payload['to']['postal_code'],
                'volumes'  => $payload['volumes'],
            ]);

            return [
                'sucesso'  => false,
                'mensagem' => "O Melhor Envio recusou a requisição: {$erro}",
            ];
        } catch (\Throwable $e) {
            Log::error('Exceção ao inserir no carrinho Melhor Envio: ' . $e->getMessage());
            return [
                'sucesso'  => false,
                'mensagem' => 'Falha de comunicação com a API do Melhor Envio: ' . $e->getMessage(),
            ];
        }
    }
}

