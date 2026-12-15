<?php

namespace App\Http\Controllers;

use App\Actions\Fortify\PasswordValidationRules;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

/** Primeiro acesso de uma conta criada pelo administrador: troca da senha temporária. */
class ChangeTemporaryPasswordController extends Controller
{
    use PasswordValidationRules;

    public function show(): View|RedirectResponse
    {
        if (! $this->user()->must_change_password) {
            return redirect()->route('home');
        }

        return view('auth.change-password', ['user' => $this->user()]);
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $this->user();
        if (! $user->must_change_password) {
            return redirect()->route('home');
        }

        $request->validate(['password' => $this->passwordRules()], attributes: ['password' => 'nova senha']);
        if (Hash::check((string) $request->input('password'), $user->password)) {
            return back()->withErrors(['password' => 'Escolha uma senha diferente da temporária.']);
        }

        // o histórico registra "Alterou o perfil: senha" pelo próprio model
        $user->forceFill(['password' => $request->input('password'), 'must_change_password' => false])->save();
        $request->session()->regenerate();

        return redirect()->route('home')->with('toast', 'Senha criada. Bem-vindo(a) ao Financee!');
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
