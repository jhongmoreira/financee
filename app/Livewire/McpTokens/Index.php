<?php

namespace App\Livewire\McpTokens;

use App\Models\McpToken;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Title('Acesso para IA (MCP)')]
class Index extends Component
{
    public ?int $editingId = null;

    public string $name = '';

    /** @var array<int, string> */
    public array $selectedScopes = [];

    public string $maxHistoryMonths = '';

    public bool $hideNotes = false;

    public string $instructions = '';

    /** Exibido uma única vez logo após criar um token. */
    public ?string $createdPlainToken = null;

    public ?string $createdTokenName = null;

    public function create(): void
    {
        $this->resetValidation();
        $this->editingId = null;
        $this->name = '';
        $this->selectedScopes = array_keys(McpToken::SCOPES);
        $this->maxHistoryMonths = '';
        $this->hideNotes = false;
        $this->instructions = '';
        $this->dispatch('open-sheet', 'mcp-token-form');
    }

    public function edit(int $id): void
    {
        $this->resetValidation();
        /** @var McpToken $token */
        $token = McpToken::query()->active()->findOrFail($id);

        $this->editingId = $token->id;
        $this->name = $token->name;
        $this->selectedScopes = $token->scopes ?? [];
        $this->maxHistoryMonths = $token->max_history_months ? (string) $token->max_history_months : '';
        $this->hideNotes = $token->hide_notes;
        $this->instructions = (string) ($token->instructions ?? '');
        $this->dispatch('open-sheet', 'mcp-token-form');
    }

    public function save(): void
    {
        $this->validate([
            'name' => ['required', 'string', 'max:80'],
            'selectedScopes' => ['required', 'array', 'min:1'],
            'selectedScopes.*' => ['string', Rule::in(array_keys(McpToken::SCOPES))],
            'maxHistoryMonths' => ['nullable', Rule::in(array_keys(McpToken::HISTORY_OPTIONS))],
            'hideNotes' => ['boolean'],
            'instructions' => ['nullable', 'string', 'max:1000'],
        ], [
            'selectedScopes.required' => 'Escolha pelo menos um módulo para liberar.',
            'selectedScopes.min' => 'Escolha pelo menos um módulo para liberar.',
        ]);

        $months = $this->maxHistoryMonths !== '' ? (int) $this->maxHistoryMonths : null;
        $instructions = trim($this->instructions) !== '' ? trim($this->instructions) : null;

        if ($this->editingId) {
            /** @var McpToken $token */
            $token = McpToken::query()->active()->findOrFail($this->editingId);
            $token->update([
                'name' => trim($this->name),
                'scopes' => array_values($this->selectedScopes),
                'max_history_months' => $months,
                'hide_notes' => $this->hideNotes,
                'instructions' => $instructions,
            ]);

            $this->dispatch('toast', message: 'Token atualizado.');
        } else {
            $generated = McpToken::generate($this->user(), [
                'name' => trim($this->name),
                'scopes' => array_values($this->selectedScopes),
                'max_history_months' => $months,
                'hide_notes' => $this->hideNotes,
                'instructions' => $instructions,
            ]);

            $this->createdPlainToken = $generated['plain'];
            $this->createdTokenName = $generated['token']->name;
            $this->dispatch('toast', message: 'Token criado. Copie agora — ele não será exibido novamente.');
        }

        $this->dispatch('close-sheet', 'mcp-token-form');
    }

    public function revoke(int $id): void
    {
        /** @var McpToken $token */
        $token = McpToken::query()->active()->findOrFail($id);
        $token->update(['revoked_at' => now()]);

        $this->dispatch('toast', message: 'Token revogado.');
    }

    public function dismissReveal(): void
    {
        $this->createdPlainToken = null;
        $this->createdTokenName = null;
    }

    public function render(): View
    {
        $tokens = McpToken::query()->active()->latest()->get();
        $endpoint = url('/mcp');

        $configSnippet = $this->createdPlainToken
            ? json_encode([
                'mcpServers' => [
                    'financee' => [
                        'url' => $endpoint,
                        'headers' => [
                            'Authorization' => 'Bearer '.$this->createdPlainToken,
                        ],
                    ],
                ],
            ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
            : null;

        return view('livewire.mcp-tokens.index', [
            'tokens' => $tokens,
            'endpoint' => $endpoint,
            'scopeOptions' => McpToken::SCOPES,
            'historyOptions' => McpToken::HISTORY_OPTIONS,
            'configSnippet' => $configSnippet,
        ]);
    }

    private function user(): User
    {
        /** @var User */
        return Auth::user();
    }
}
