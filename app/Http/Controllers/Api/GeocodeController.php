<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Geocoding\GeocoderUnavailableException;
use App\Services\Geocoding\NominatimGeocoder;
use Illuminate\Http\Request;

/** Геокодирование для выбора адреса на карте. */
class GeocodeController extends Controller
{
    public function reverse(Request $request, NominatimGeocoder $geocoder)
    {
        $data = $request->validate([
            'lat' => 'required|numeric|between:-90,90',
            'lng' => 'required|numeric|between:-180,180',
        ]);

        try {
            return response()->json($geocoder->reverse((float) $data['lat'], (float) $data['lng']));
        } catch (GeocoderUnavailableException $e) {
            return $this->unavailable();
        }
    }

    public function search(Request $request, NominatimGeocoder $geocoder)
    {
        $data = $request->validate([
            'q'   => 'required|string|min:2|max:200',
            'lat' => 'nullable|numeric|between:-90,90|required_with:lng',
            'lng' => 'nullable|numeric|between:-180,180|required_with:lat',
        ]);

        try {
            return response()->json([
                'results' => $geocoder->search(
                    trim($data['q']),
                    isset($data['lat']) ? (float) $data['lat'] : null,
                    isset($data['lng']) ? (float) $data['lng'] : null
                ),
            ]);
        } catch (GeocoderUnavailableException $e) {
            return $this->unavailable();
        }
    }

    // message обязателен: по нему фронт отличает этот 503 от «сервер
    // недоступен» (см. isNetworkError в useServerConnection.ts)
    private function unavailable()
    {
        return response()->json(['message' => 'Сервис адресов временно недоступен.'], 503);
    }
}
