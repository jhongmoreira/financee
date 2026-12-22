<?php

namespace App\Mcp;

use App\Models\McpToken;
use InvalidArgumentException;
use stdClass;
use Throwable;

/**
 * Dispatcher JSON-RPC 2.0 do servidor MCP (somente leitura) do Financee.
 */
class McpServer
{
    private const SUPPORTED_VERSIONS = [
        '2025-11-25',
        '2025-06-18',
        '2025-03-26',
        '2024-11-05',
    ];

    private const DEFAULT_VERSION = '2025-03-26';

    public function __construct(private McpTools $tools) {}

    /**
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>|null null para notificações JSON-RPC (sem id)
     */
    public function handle(array $request, McpToken $token): ?array
    {
        $hasId = array_key_exists('id', $request);
        $id = $request['id'] ?? null;
        $method = $request['method'] ?? null;
        $params = is_array($request['params'] ?? null) ? $request['params'] : [];

        if (($request['jsonrpc'] ?? null) !== '2.0' || ! is_string($method)) {
            return $hasId ? $this->error($id, -32600, 'Requisição JSON-RPC inválida.') : null;
        }

        // Notificações (ex.: notifications/initialized, notifications/cancelled)
        if (! $hasId) {
            return null;
        }

        return match ($method) {
            'initialize' => $this->result($id, $this->initialize($params, $token)),
            'ping' => $this->result($id, new stdClass),
            'tools/list' => $this->result($id, ['tools' => $this->tools->definitionsFor($token)]),
            'tools/call' => $this->callTool($id, $params, $token),
            default => $this->error($id, -32601, "Método não encontrado: {$method}"),
        };
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function initialize(array $params, McpToken $token): array
    {
        $requested = is_string($params['protocolVersion'] ?? null) ? $params['protocolVersion'] : null;
        $version = $requested !== null && in_array($requested, self::SUPPORTED_VERSIONS, true)
            ? $requested
            : self::DEFAULT_VERSION;

        $instructions = implode("\n", array_filter([
            'Você está conectado ao Financee, um aplicativo de finanças pessoais (acesso SOMENTE LEITURA).',
            'Todos os valores monetários já são retornados em reais (campo "brl" numérico, "formatted" em pt-BR e "cents" inteiro em centavos). Use "formatted" ou "brl" ao responder ao usuário.',
            'Compras no cartão de crédito entram nas despesas, orçamentos e relatórios pelo mês de VENCIMENTO da fatura (estornos abatem).',
            'Investimentos têm saldo separado e nunca entram no saldo geral, previsão ou relatórios de despesa.',
            $token->instructions ? "\nInstruções do usuário:\n".$token->instructions : null,
        ]));

        return [
            'protocolVersion' => $version,
            'capabilities' => [
                'tools' => ['listChanged' => false],
            ],
            'serverInfo' => [
                'name' => 'financee',
                'title' => 'Financee',
                'version' => '1.0.0',
            ],
            'instructions' => $instructions,
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function callTool(mixed $id, array $params, McpToken $token): array
    {
        $name = $params['name'] ?? null;
        $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

        if (! is_string($name) || $name === '') {
            return $this->error($id, -32602, 'Parâmetro "name" é obrigatório.');
        }

        $scope = $this->tools->scopeFor($name);

        if ($scope === null) {
            return $this->error($id, -32602, "Tool desconhecida: {$name}");
        }

        if (! $token->hasScope($scope)) {
            return $this->error($id, -32003, "Este token não tem permissão para acessar o módulo \"{$scope}\" ({$name}).");
        }

        try {
            $data = $this->tools->call($name, $arguments, $token);
        } catch (InvalidArgumentException $e) {
            return $this->result($id, [
                'content' => [['type' => 'text', 'text' => $e->getMessage()]],
                'isError' => true,
            ]);
        } catch (Throwable) {
            return $this->result($id, [
                'content' => [['type' => 'text', 'text' => 'Erro interno ao consultar os dados no Financee.']],
                'isError' => true,
            ]);
        }

        return $this->result($id, [
            'content' => [[
                'type' => 'text',
                'text' => (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
            ]],
            'isError' => false,
        ]);
    }

    /** @return array<string, mixed> */
    private function result(mixed $id, mixed $result): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result,
        ];
    }

    /** @return array<string, mixed> */
    private function error(mixed $id, int $code, string $message): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => $code, 'message' => $message],
        ];
    }
}
