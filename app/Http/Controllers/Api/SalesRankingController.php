<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SalesRankingRequest;
use App\Services\SalesRanking\SalesRankingReport;
use App\Support\XlsxWriter;
use Illuminate\Http\JsonResponse;

/**
 * Страница «Рейтинг продаж». Доступ — permission:reports.view (см. routes/api.php).
 * Контроллер тонкий: валидация в SalesRankingRequest, расчёты в Services\SalesRanking.
 */
class SalesRankingController extends Controller
{
    private function report(SalesRankingRequest $request): SalesRankingReport
    {
        return new SalesRankingReport($request->normalized(), $request->period());
    }

    public function filters(SalesRankingRequest $request): JsonResponse
    {
        return response()->json($this->report($request)->filterOptions());
    }

    public function overview(SalesRankingRequest $request): JsonResponse
    {
        return response()->json($this->report($request)->overview());
    }

    public function chart(SalesRankingRequest $request): JsonResponse
    {
        return response()->json($this->report($request)->chart());
    }

    public function products(SalesRankingRequest $request): JsonResponse
    {
        return response()->json($this->report($request)->products());
    }

    public function selfService(SalesRankingRequest $request): JsonResponse
    {
        return response()->json($this->report($request)->selfService((string) $request->input('sort', 'units')));
    }

    public function categories(SalesRankingRequest $request): JsonResponse
    {
        return response()->json($this->report($request)->categoriesBlock());
    }

    public function heatmap(SalesRankingRequest $request): JsonResponse
    {
        return response()->json($this->report($request)->heatmap());
    }

    public function noSales(SalesRankingRequest $request): JsonResponse
    {
        return response()->json($this->report($request)->noSales());
    }

    public function product(SalesRankingRequest $request, int $product): JsonResponse
    {
        $data = $this->report($request)->productDetail($product);

        return $data ? response()->json($data) : response()->json(['message' => 'За период по товару нет продаж.'], 404);
    }

    public function export(SalesRankingRequest $request)
    {
        if ($request->input('format') === 'pdf') {
            $pdf = (new \App\Services\SalesRanking\SalesRankingPdf($this->report($request), $request->normalized()))->render();

            return response($pdf, 200, [
                'Content-Type'        => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="sales-ranking-' . $request->period()->start->format('Ymd') . '-' . $request->period()->end->format('Ymd') . '.pdf"',
            ]);
        }

        [$head, $rows] = $this->report($request)->exportTable();
        $name = 'sales-ranking-' . $request->period()->start->format('Ymd') . '-' . $request->period()->end->format('Ymd');

        if ($request->input('format', 'csv') === 'xlsx') {
            return response(XlsxWriter::build($head, $rows, 'Рейтинг продаж'), 200, [
                'Content-Type'        => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="' . $name . '.xlsx"',
            ]);
        }

        // CSV для Excel: BOM (иначе кириллица ломается), разделитель «;», десятичная запятая
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, $head, ';');
        foreach ($rows as $row) {
            fputcsv($out, array_map(fn ($v) => is_float($v) || is_int($v) ? str_replace('.', ',', (string) $v) : $v, $row), ';');
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return response($csv, 200, [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $name . '.csv"',
        ]);
    }
}
