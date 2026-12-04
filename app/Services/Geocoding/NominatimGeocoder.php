<?php

namespace App\Services\Geocoding;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Адреса по данным OpenStreetMap (сервис Nominatim).
 *
 * Запросы идут через сервер, а не из браузера, из-за правил публичного
 * Nominatim (https://operations.osmfoundation.org/policies/nominatim/):
 * не больше 1 запроса в секунду на всё приложение, свой User-Agent, кэш
 * ответов и запрет поиска «по мере набора».
 */
class NominatimGeocoder
{
    private const CACHE_SECONDS = 7 * 24 * 60 * 60;

    /** Минимальный интервал между запросами к Nominatim, секунды */
    private const MIN_INTERVAL = 1.0;

    /** Адрес точки. found = false — для этого места адреса нет. */
    public function reverse(float $lat, float $lng): array
    {
        // 5 знаков ≈ 1 м: соседние точки берут ответ из кэша
        $params = [
            'lat'  => sprintf('%.5F', $lat),
            'lon'  => sprintf('%.5F', $lng),
            'zoom' => 18,
        ];

        $data = $this->cached('reverse', $params);

        return $this->formatAddress($data['address'] ?? []);
    }

    /** Поиск по тексту. $lat/$lng — центр карты: ближние результаты выше. */
    public function search(string $query, ?float $lat = null, ?float $lng = null): array
    {
        $params = ['q' => $query, 'limit' => 6];

        if ($lat !== null && $lng !== null) {
            $lat = round($lat, 1);
            $lng = round($lng, 1);
            $params['viewbox'] = implode(',', [$lng - 0.5, $lat + 0.5, $lng + 0.5, $lat - 0.5]);
        }

        $results = [];

        foreach ($this->cached('search', $params) as $item) {
            if (! isset($item['lat'], $item['lon'])) {
                continue;
            }

            $formatted = $this->formatAddress($item['address'] ?? []);
            $box       = $item['boundingbox'] ?? null; // [юг, север, запад, восток]

            $results[] = [
                'title'    => ($item['name'] ?? '') ?: ($formatted['address'] ?: ($item['display_name'] ?? '')),
                'subtitle' => $item['display_name'] ?? '',
                'lat'      => (float) $item['lat'],
                'lng'      => (float) $item['lon'],
                'bounds'   => is_array($box) && count($box) === 4
                    ? [[(float) $box[0], (float) $box[2]], [(float) $box[1], (float) $box[3]]]
                    : null,
            ];
        }

        return $results;
    }

    /** Разбирает поля address из ответа Nominatim в части и строку для поля «Адрес». */
    public function formatAddress(array $address): array
    {
        $pick = function (string ...$keys) use ($address): ?string {
            foreach ($keys as $key) {
                if (! empty($address[$key])) {
                    return (string) $address[$key];
                }
            }

            return null;
        };

        $country    = $pick('country');
        $region     = $pick('state', 'region');
        $district   = $pick('city_district', 'county', 'state_district', 'district');
        $city       = $pick('city', 'town');
        $village    = $pick('village', 'hamlet', 'isolated_dwelling');
        $settlement = $city ?? $village ?? $pick('municipality');
        // Микрорайон/жилмассив: там, где нет названий улиц, адрес строится по нему
        $area       = $pick('neighbourhood', 'suburb', 'quarter', 'residential');
        $street     = $pick('road', 'pedestrian', 'footway');
        $house      = $pick('house_number');

        $parts = [];

        if ($country && ($address['country_code'] ?? 'kg') !== 'kg') {
            $parts[] = $country;
        }
        // Для города область и район только удлиняют строку, для села без них
        // непонятно, о каком из одноимённых идёт речь
        if (! $city) {
            $parts[] = $region;
            $parts[] = $pick('county', 'state_district', 'district');
        }
        if ($city) {
            $parts[] = $this->withPrefix('г.', $city);
        } elseif ($village) {
            $parts[] = $this->withPrefix('с.', $village);
        } else {
            $parts[] = $settlement;
        }
        if (! $street) {
            $parts[] = $area;
        }
        $parts[] = $street;
        $parts[] = $house;

        $found = (bool) ($region || $district || $settlement || $area || $street);
        $line  = $found
            ? mb_substr(implode(', ', array_unique(array_filter($parts))), 0, 255)
            : '';

        return [
            'found'   => $found,
            'address' => $line,
            // Есть и улица (или микрорайон), и номер дома
            'precise' => (bool) (($street || $area) && $house),
            'parts'   => [
                'country'    => $country,
                'region'     => $region,
                'district'   => $district,
                'settlement' => $settlement,
                'street'     => $street,
                'house'      => $house,
            ],
        ];
    }

    private function withPrefix(string $prefix, string $name): string
    {
        // «село Лебединовка», «г. Ош», «Лебединовка айылы» — тип уже в названии
        return preg_match('/^(г\.|город|с\.|село|пгт|пос[её]лок)\s|\s(шаары|айылы)$/iu', $name)
            ? $name
            : "{$prefix} {$name}";
    }

    private function cached(string $endpoint, array $params): array
    {
        $key = 'geocoder:' . $endpoint . ':' . md5(json_encode($params));

        // Ошибки не кэшируются: request() бросает исключение
        return Cache::remember($key, self::CACHE_SECONDS, fn () => $this->request($endpoint, $params));
    }

    private function request(string $endpoint, array $params): array
    {
        $config = config('services.geocoder');

        try {
            // Общая очередь на всех покупателей: по одному запросу в секунду
            return Cache::lock('geocoder:lock', 15)->block(5, function () use ($config, $endpoint, $params) {
                $wait = self::MIN_INTERVAL - (microtime(true) - (float) Cache::get('geocoder:last_request', 0));
                if ($wait > 0) {
                    usleep((int) ($wait * 1000000));
                }
                Cache::put('geocoder:last_request', microtime(true), 60);

                $response = Http::withHeaders(['User-Agent' => $config['user_agent']])
                    ->withOptions(['connect_timeout' => 3])
                    ->timeout(6)
                    ->get(rtrim($config['url'], '/') . '/' . $endpoint, $params + [
                        'format'          => 'jsonv2',
                        'addressdetails'  => 1,
                        'accept-language' => 'ru',
                    ]);

                if (! $response->successful() || ! is_array($response->json())) {
                    Log::warning('Геокодер ответил ошибкой', ['status' => $response->status()]);
                    throw new GeocoderUnavailableException();
                }

                return $response->json();
            });
        } catch (LockTimeoutException $e) {
            throw new GeocoderUnavailableException('Очередь геокодера занята', 0, $e);
        } catch (ConnectionException $e) {
            Log::warning('Геокодер недоступен: ' . $e->getMessage());
            throw new GeocoderUnavailableException('Геокодер недоступен', 0, $e);
        }
    }
}
