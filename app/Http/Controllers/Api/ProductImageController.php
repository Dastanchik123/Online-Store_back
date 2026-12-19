<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * «Удалить фон» в карточке товара. Фото отправляется в локальную службу
 * (проект «Белый фон фото», rembg), назад приходит webp на белом фоне.
 * Ничего не сохраняет: файл подставляется в форму и попадает на диск только
 * обычным «Сохранить» товара, поэтому до сохранения можно вернуть оригинал.
 */
class ProductImageController extends Controller
{
    public function removeBackground(Request $request)
    {
        // Либо загруженный файл (новое фото в форме), либо путь уже сохранённого
        // фото товара на диске public (products/...).
        $request->validate([
            'image' => 'required_without:path|image|mimes:jpeg,png,jpg,webp|max:20480',
            'path'  => 'required_without:image|string|max:255',
        ]);

        if ($request->hasFile('image')) {
            $bytes = file_get_contents($request->file('image')->getRealPath());
        } else {
            $path = ltrim((string) $request->input('path'), '/');
            if (! preg_match('#^products/[A-Za-z0-9_./-]+$#', $path) || str_contains($path, '..')
                || ! Storage::disk('public')->exists($path)) {
                return response()->json(['message' => 'Фото не найдено'], 404);
            }
            $bytes = Storage::disk('public')->get($path);
        }

        $url = rtrim((string) config('services.rembg.url'), '/');
        if ($url === '') {
            return response()->json(['message' => 'Служба удаления фона не настроена'], 503);
        }

        try {
            $resp = Http::timeout((int) config('services.rembg.timeout', 120))
                ->withBody($bytes, 'application/octet-stream')
                ->post($url . '/?size=1200&margin=0.06');
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Служба удаления фона не запущена. Запустите start-service.ps1'], 503);
        }

        if (! $resp->successful()) {
            return response()->json(['message' => trim($resp->body()) ?: 'Не удалось удалить фон'], 422);
        }

        return response()->json([
            'image' => 'data:image/webp;base64,' . base64_encode($resp->body()),
        ]);
    }
}
