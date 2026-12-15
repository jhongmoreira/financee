<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Conta criada pelo administrador entra com senha temporária: até escolher a
 * própria senha, qualquer página leva para a tela de troca (sair continua liberado).
 */
class EnsurePasswordIsChanged
{
    private const ALLOWED = ['password.change', 'password.change.update', 'logout'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();
        if ($user instanceof User && $user->must_change_password && ! $request->routeIs(...self::ALLOWED)) {
            return $request->expectsJson()
                ? response()->json(['message' => 'Troque a senha temporária para continuar.'], 403)
                : redirect()->route('password.change');
        }

        return $next($request);
    }
}
