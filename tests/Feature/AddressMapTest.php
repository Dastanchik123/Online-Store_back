<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AddressMapTest extends TestCase
{
    use RefreshDatabase;

    private function userWithCart(): User
    {
        $user    = User::factory()->create();
        $product = Product::factory()->create(['price' => 100, 'stock_quantity' => 5]);
        $cart    = Cart::factory()->create(['user_id' => $user->id]);
        CartItem::factory()->create([
            'cart_id'    => $cart->id,
            'product_id' => $product->id,
            'quantity'   => 1,
            'price'      => 100,
        ]);

        return $user;
    }

    private function orderPayload(array $address = []): array
    {
        return [
            'shipping_address' => $address + [
                'first_name'     => 'Иван',
                'last_name'      => 'Иванов',
                'country'        => 'KG',
                'city'           => 'Бишкек',
                'address_line_1' => 'г. Бишкек, проспект Чуй, 114',
            ],
            'payment_method' => 'cash',
        ];
    }

    public function test_order_saves_map_point_with_the_address()
    {
        $response = $this->actingAs($this->userWithCart())->postJson('/api/orders', $this->orderPayload([
            'latitude'  => 42.8765432,
            'longitude' => 74.6054321,
        ]));

        $response->assertStatus(201);
        $address = Address::first();
        $this->assertSame('г. Бишкек, проспект Чуй, 114', $address->address_line_1);
        $this->assertSame('Иван', $address->first_name);
        $this->assertEqualsWithDelta(42.8765432, $address->latitude, 0.0000001);
        $this->assertEqualsWithDelta(74.6054321, $address->longitude, 0.0000001);
    }

    public function test_order_without_map_point_still_works()
    {
        $response = $this->actingAs($this->userWithCart())->postJson('/api/orders', $this->orderPayload([
            'latitude'  => null,
            'longitude' => null,
        ]));

        $response->assertStatus(201);
        $this->assertNull(Address::first()->latitude);
        $this->assertNull(Address::first()->longitude);
    }

    public function test_order_rejects_invalid_or_half_filled_point()
    {
        $user = $this->userWithCart();

        $this->actingAs($user)->postJson('/api/orders', $this->orderPayload(['latitude' => 120, 'longitude' => 74]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('shipping_address.latitude');

        $this->actingAs($user)->postJson('/api/orders', $this->orderPayload(['latitude' => 42.8]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('shipping_address.longitude');

        $this->assertSame(0, Address::count());
    }

    public function test_reverse_geocoding_builds_address_and_caches_it()
    {
        Http::fake(['*' => Http::response([
            'address' => [
                'house_number' => '114',
                'road'         => 'проспект Чуй',
                'city'         => 'Бишкек',
                'country'      => 'Кыргызстан',
                'country_code' => 'kg',
            ],
        ])]);

        $user = User::factory()->create();

        $this->actingAs($user)->getJson('/api/geocode/reverse?lat=42.87654&lng=74.60543')
            ->assertOk()
            ->assertJson([
                'found'   => true,
                'precise' => true,
                'address' => 'г. Бишкек, проспект Чуй, 114',
                'parts'   => ['country' => 'Кыргызстан', 'street' => 'проспект Чуй', 'house' => '114'],
            ]);

        // Точка в пределах метра — из кэша, без второго запроса наружу
        $this->actingAs($user)->getJson('/api/geocode/reverse?lat=42.876541&lng=74.605431')->assertOk();

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->hasHeader('User-Agent', config('services.geocoder.user_agent')));
    }

    public function test_village_address_keeps_region_and_district()
    {
        Http::fake(['*' => Http::response([
            'address' => [
                'road'         => 'улица Ленина',
                'village'      => 'Лебединовка',
                'county'       => 'Аламудунский район',
                'state'        => 'Чуйская область',
                'country'      => 'Кыргызстан',
                'country_code' => 'kg',
            ],
        ])]);

        $this->actingAs(User::factory()->create())->getJson('/api/geocode/reverse?lat=42.89&lng=74.68')
            ->assertOk()
            ->assertJson([
                'precise' => false,
                'address' => 'Чуйская область, Аламудунский район, с. Лебединовка, улица Ленина',
            ]);
    }

    public function test_point_without_address_is_reported_as_not_found()
    {
        Http::fake(['*' => Http::response(['error' => 'Unable to geocode'])]);

        $this->actingAs(User::factory()->create())->getJson('/api/geocode/reverse?lat=0&lng=-30')
            ->assertOk()
            ->assertJson(['found' => false, 'address' => '']);
    }

    public function test_search_returns_places()
    {
        Http::fake(['*' => Http::response([[
            'name'         => 'ЦУМ Айчурек',
            'display_name' => 'ЦУМ Айчурек, проспект Чуй, Бишкек, Кыргызстан',
            'lat'          => '42.8756',
            'lon'          => '74.6150',
            'boundingbox'  => ['42.875', '42.876', '74.614', '74.616'],
            'address'      => ['road' => 'проспект Чуй', 'city' => 'Бишкек', 'country_code' => 'kg'],
        ]])]);

        $this->actingAs(User::factory()->create())
            ->getJson('/api/geocode/search?q=' . urlencode('ЦУМ') . '&lat=42.87&lng=74.59')
            ->assertOk()
            ->assertJsonPath('results.0.title', 'ЦУМ Айчурек')
            ->assertJsonPath('results.0.lat', 42.8756)
            ->assertJsonPath('results.0.bounds.0.1', 74.614);
    }

    public function test_geocoder_failure_returns_message_and_is_not_cached()
    {
        Http::fakeSequence()
            ->push('error', 500)
            ->push(['address' => ['city' => 'Ош', 'country_code' => 'kg']]);

        $user = User::factory()->create();

        $this->actingAs($user)->getJson('/api/geocode/reverse?lat=40.51&lng=72.8')
            ->assertStatus(503)
            ->assertJsonStructure(['message']);

        $this->actingAs($user)->getJson('/api/geocode/reverse?lat=40.51&lng=72.8')
            ->assertOk()
            ->assertJson(['address' => 'г. Ош']);
    }

    public function test_geocoding_requires_authentication()
    {
        $this->getJson('/api/geocode/reverse?lat=42&lng=74')->assertStatus(401);
        $this->getJson('/api/geocode/search?q=Bishkek')->assertStatus(401);
    }
}
