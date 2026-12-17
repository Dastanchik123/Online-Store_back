<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/**
 * Автообновление мобильного приложения. Что выпущено, лежит в
 * public/app-updates/latest.json — его и сами файлы кладёт скрипт
 * Online-Store_front/scripts/release-mobile.mjs. Файлы телефон качает как
 * статику, мимо Laravel: скачивание не занимает обработчик PHP.
 */
class MobileUpdateController extends Controller
{
    /**
     * Интерфейс (@capgo/capacitor-updater, updateUrl в capacitor.config.ts).
     * Формат ответа задан плагином: {version, url, checksum} — скачать,
     * {kind: up_to_date} — обновлять нечего.
     */
    public function bundle(Request $request)
    {
        $bundle  = $this->latest('bundle');
        $native  = (int) $request->input('version_code');
        $current = (string) $request->input('version_name');

        // Пока приложение работает на интерфейсе из самого APK, плагин
        // называет его «builtin», а версию APK присылает отдельно
        if ($current === '' || $current === 'builtin') {
            $current = (string) $request->input('version_build');
        }

        // Только для того APK, под который интерфейс собран: в другом может
        // не быть нужной Android-части. И только вверх — иначе телефон со
        // свежим APK откатился бы на старый интерфейс
        if (!$bundle
            || $native !== (int) $bundle['version_code']
            || !version_compare($bundle['version'], $current, '>')) {
            return response()->json(['kind' => 'up_to_date', 'message' => 'Обновлений нет']);
        }

        return response()->json([
            'version'  => $bundle['version'],
            'url'      => url('app-updates/' . $bundle['file']),
            'checksum' => $bundle['sha256'],
        ]);
    }

    /** Новый APK — нужен, только когда изменилась Android-часть. */
    public function apk(Request $request)
    {
        $apk = $this->latest('apk');

        if (!$apk || (int) $request->query('version_code') >= (int) $apk['version_code']) {
            return response()->json(['apk' => null]);
        }

        return response()->json(['apk' => [
            'version' => $apk['version'],
            'url'     => url('app-updates/' . $apk['file']),
            'sha256'  => $apk['sha256'],
            'size'    => $apk['size'],
        ]]);
    }

    /** Запись о выпуске или null, если ничего не выпущено или файл пропал. */
    private function latest(string $kind): ?array
    {
        $dir  = config('services.mobile_updates.dir');
        $data = is_file("$dir/latest.json")
            ? json_decode((string) file_get_contents("$dir/latest.json"), true)
            : null;
        $entry = $data[$kind] ?? null;

        return $entry && is_file("$dir/{$entry['file']}") ? $entry : null;
    }
}
