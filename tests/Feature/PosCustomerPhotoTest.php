<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// Фото должника: при создании клиента на кассе, у существующего клиента,
// в выдаче поиска и при создании пользователя в админке.
class PosCustomerPhotoTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_created_with_photo(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create(['role' => 'admin']);

        $res = $this->actingAs($admin)->post('/api/pos/customers', [
            'name'  => 'Должник',
            'phone' => '+996555111222',
            'photo' => UploadedFile::fake()->image('p.jpg', 200, 200),
        ], ['Accept' => 'application/json'])->assertStatus(201);

        $path = User::where('phone', '+996555111222')->value('avatar_path');
        $this->assertNotNull($path);
        Storage::disk('public')->assertExists($path);
        $this->assertNotEmpty($res->json('customer.avatar_url'));

        $found = $this->actingAs($admin)->getJson('/api/pos/customers?search=Должник')->assertOk();
        $this->assertNotEmpty($found->json('data.0.avatar_url'));
    }

    public function test_existing_customer_photo_is_not_overwritten_on_create(): void
    {
        Storage::fake('public');
        $admin    = User::factory()->create(['role' => 'admin']);
        $customer = User::factory()->create(['role' => 'user', 'phone' => '+996555333444', 'avatar_path' => null]);

        $this->actingAs($admin)->post('/api/pos/customers', [
            'name' => 'X', 'phone' => '+996555333444',
            'photo' => UploadedFile::fake()->image('a.jpg'),
        ], ['Accept' => 'application/json'])->assertOk();
        $first = $customer->fresh()->avatar_path;
        $this->assertNotNull($first);

        $this->actingAs($admin)->post('/api/pos/customers', [
            'name' => 'X', 'phone' => '+996555333444',
            'photo' => UploadedFile::fake()->image('b.jpg'),
        ], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame($first, $customer->fresh()->avatar_path);
    }

    public function test_cashier_can_set_photo_for_customer_only(): void
    {
        Storage::fake('public');
        $admin    = User::factory()->create(['role' => 'admin']);
        $customer = User::factory()->create(['role' => 'user']);

        $this->actingAs($admin)->post("/api/pos/customers/{$customer->id}/photo", [
            'photo' => UploadedFile::fake()->image('a.jpg'),
        ], ['Accept' => 'application/json'])->assertOk();
        $old = $customer->fresh()->avatar_path;
        Storage::disk('public')->assertExists($old);

        $this->actingAs($admin)->post("/api/pos/customers/{$customer->id}/photo", [
            'photo' => UploadedFile::fake()->image('b.jpg'),
        ], ['Accept' => 'application/json'])->assertOk();
        Storage::disk('public')->assertMissing($old);

        $this->actingAs($admin)->post("/api/pos/customers/{$admin->id}/photo", [
            'photo' => UploadedFile::fake()->image('c.jpg'),
        ], ['Accept' => 'application/json'])->assertStatus(422);
    }

    public function test_admin_creates_user_with_avatar(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create(['role' => 'admin']);
        \App\Models\Role::firstOrCreate(['name' => 'user'], ['label' => 'Покупатель', 'is_system' => true]);

        $this->actingAs($admin)->post('/api/users', [
            'name' => 'Новый', 'role' => 'user', 'phone' => '+996555777888',
            'avatar' => UploadedFile::fake()->image('a.jpg'),
        ], ['Accept' => 'application/json'])->assertStatus(201);

        $this->assertNotNull(User::where('phone', '+996555777888')->value('avatar_path'));
    }
}
