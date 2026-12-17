<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** Автообновление мобильного приложения: кому какую версию предлагает сервер. */
class MobileUpdateTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/app-updates-' . uniqid();
        File::makeDirectory($this->dir);
        config(['services.mobile_updates.dir' => $this->dir]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function release(array $data): void
    {
        foreach ($data as $entry) {
            file_put_contents("{$this->dir}/{$entry['file']}", 'x');
        }
        file_put_contents("{$this->dir}/latest.json", json_encode($data));
    }

    private function bundle(string $version, int $versionCode): array
    {
        return ['version' => $version, 'version_code' => $versionCode, 'file' => "bundle-$version.zip", 'sha256' => 'abc', 'size' => 1];
    }

    private function check(int $versionCode, string $current, string $apkVersion)
    {
        return $this->postJson('/api/mobile/update', [
            'version_code' => (string) $versionCode, 'version_name' => $current, 'version_build' => $apkVersion,
        ])->assertOk();
    }

    public function test_nothing_released_means_up_to_date()
    {
        $this->check(3, 'builtin', '1.3.0')->assertJson(['kind' => 'up_to_date']);
        $this->getJson('/api/mobile/apk?version_code=3')->assertOk()->assertExactJson(['apk' => null]);
    }

    public function test_newer_bundle_is_offered_to_matching_apk()
    {
        $this->release(['bundle' => $this->bundle('1.3.10', 3)]);

        $this->check(3, 'builtin', '1.3.0')->assertExactJson([
            'version' => '1.3.10', 'url' => url('app-updates/bundle-1.3.10.zip'), 'checksum' => 'abc',
        ]);
        // 1.3.9 < 1.3.10 — сравнение версий, а не строк
        $this->check(3, '1.3.9', '1.3.0')->assertJson(['version' => '1.3.10']);
        $this->check(3, '1.3.10', '1.3.0')->assertJson(['kind' => 'up_to_date']);
    }

    public function test_bundle_is_not_offered_to_other_apk()
    {
        // Старый APK: нужной Android-части в нём нет
        $this->release(['bundle' => $this->bundle('1.4.1', 4)]);
        $this->check(3, 'builtin', '1.3.0')->assertJson(['kind' => 'up_to_date']);

        // Новый APK не откатывается на интерфейс прошлого
        $this->release(['bundle' => $this->bundle('1.3.5', 3)]);
        $this->check(4, 'builtin', '1.4.0')->assertJson(['kind' => 'up_to_date']);
    }

    public function test_url_is_https_behind_the_proxy()
    {
        $this->release(['bundle' => $this->bundle('1.3.1', 3)]);

        $this->postJson('/api/mobile/update', ['version_code' => '3', 'version_name' => 'builtin', 'version_build' => '1.3.0'], [
            'X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'shop.example',
        ])->assertOk()->assertJson(['url' => 'https://shop.example/app-updates/bundle-1.3.1.zip']);
    }

    public function test_apk_is_offered_only_to_older_apk()
    {
        $this->release(['apk' => ['version' => '1.4.0', 'version_code' => 4, 'file' => 'kurulush-1.4.0.apk', 'sha256' => 'def', 'size' => 14000000]]);

        $this->getJson('/api/mobile/apk?version_code=3')->assertOk()->assertExactJson(['apk' => [
            'version' => '1.4.0', 'url' => url('app-updates/kurulush-1.4.0.apk'), 'sha256' => 'def', 'size' => 14000000,
        ]]);
        $this->getJson('/api/mobile/apk?version_code=4')->assertOk()->assertExactJson(['apk' => null]);
    }

    public function test_missing_file_is_not_offered()
    {
        $this->release(['bundle' => $this->bundle('1.3.1', 3)]);
        unlink("{$this->dir}/bundle-1.3.1.zip");
        $this->check(3, 'builtin', '1.3.0')->assertJson(['kind' => 'up_to_date']);
    }
}
