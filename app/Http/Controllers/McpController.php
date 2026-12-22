<?php

namespace App\Http\Controllers;

use App\Mcp\McpServer;
use App\Models\McpToken;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Endpoint Streamable HTTP (stateless) para o protocolo MCP (JSON-RPC 2.0).
 */
class McpController extends Controller
{
    public function __invoke(Request $request, McpServer $server): Response
    {
        if ($request->isMethod('GET')) {
            return response('', 405, ['Allow' => 'POST, DELETE, OPTIONS']);
        }

        if ($request->isMethod('DELETE')) {
            return response('', 204);
        }

        /** @var McpToken $token */
        $token = $request->attributes->get('mcp_token');

        $raw = (string) $request->getContent();
        $payload = json_decode($raw, true);

        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($payload)) {
            return response()->json([
                'jsonrpc' => '2.0',
                'id' => null,
                'error' => ['code' => -32700, 'message' => 'JSON inválido.'],
            ], 400);
        }

        // Batch JSON-RPC
        if (array_is_list($payload)) {
            if ($payload === []) {
                return response()->json([
                    'jsonrpc' => '2.0',
                    'id' => null,
                    'error' => ['code' => -32600, 'message' => 'Requisição em lote vazia.'],
                ], 400);
            }

            $responses = [];
            foreach ($payload as $item) {
                if (! is_array($item)) {
                    $responses[] = [
                        'jsonrpc' => '2.0',
                        'id' => null,
                        'error' => ['code' => -32600, 'message' => 'Item inválido no lote.'],
                    ];

                    continue;
                }

                $result = $server->handle($item, $token);
                if ($result !== null) {
                    $responses[] = $result;
                }
            }

            if ($responses === []) {
                return response('', 202);
            }

            return response()->json($responses, 200);
        }

        $result = $server->handle($payload, $token);

        if ($result === null) {
            return response('', 202);
        }

        return response()->json($result, 200);
    }
}
