<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PosTerminal;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

// Регистрация касс для входа бейджем + PIN. Регистрирует администратор
// (его email и пароль вводятся на кассе один раз — tunnel\login.ps1); касса
// получает секрет и дальше пускает кассиров только по бейджу + PIN.
class PosTerminalController extends Controller
{
    public function index()
    {
        return response()->json(PosTerminal::latest()->get());
    }

    public function register(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:100',
        ]);

        $secret = Str::random(64);
        $terminal = PosTerminal::create([
            'name'          => $validated['name'],
            'token_hash'    => hash('sha256', $secret),
            'registered_by' => $request->user()->id,
        ]);

        return response()->json([
            'terminal_token' => $secret,
            'terminal'       => ['id' => $terminal->id, 'name' => $terminal->name],
        ], 201);
    }

    // Украденная или списанная касса: секрет больше не действует, вошедший
    // на ней кассир сразу теряет доступ
    public function revoke(PosTerminal $terminal)
    {
        $terminal->update(['revoked_at' => Carbon::now()]);
        PersonalAccessToken::where('name', $terminal->staffTokenName())->delete();

        return response()->json(['status' => 'revoked']);
    }
}
