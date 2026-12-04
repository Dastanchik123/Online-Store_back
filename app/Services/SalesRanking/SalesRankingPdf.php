<?php

namespace App\Services\SalesRanking;

use Barryvdh\DomPDF\Facade\Pdf;

/**
 * PDF-версия страницы «Рейтинг продаж»: A4 альбомная (297×210 мм, ширина больше высоты).
 * Берёт те же готовые блоки, что и экран (SalesRankingReport), поэтому числа совпадают.
 * Диаграммы рисуются как SVG с прямыми цветами (dompdf не понимает CSS-переменные)
 * и вставляются картинками data:image/svg+xml.
 */
class SalesRankingPdf
{
    public const CASHIER = '#0ea5a4';  // обычная касса — бирюзовый
    public const SELF    = '#4338ca';  // самообслуживание — индиго
    public const LINE    = '#f59e0b';  // линия доли — янтарный
    private const INK    = '#1f2937';
    private const MUTED  = '#6b7280';
    private const GRID   = '#e5e7eb';

    public function __construct(private SalesRankingReport $report, private array $params)
    {
    }

    public function render(): string
    {
        ini_set('memory_limit', '512M');
        set_time_limit(120);

        $overview = $this->report->overview();
        $chart    = $this->report->chart();
        $products = $this->report->withParams(['per_page' => 25, 'page' => 1])->products();
        $self     = $this->report->selfService('units');
        $cats     = $this->report->categoriesBlock();
        $heat     = $this->report->heatmap();
        $cur      = $overview['currency'];

        $roots = array_values(array_filter($cats['rows'], fn ($r) => $r['depth'] === 0));
        $p     = $overview['period'];

        $data = [
            'title'    => 'Рейтинг продаж',
            'period'   => $p['date_from'] === $p['date_to'] ? self::date($p['date_from']) : self::date($p['date_from']) . ' – ' . self::date($p['date_to']),
            'channel'  => match ($this->params['channel'] ?? 'all') { 'cashier' => 'Обычная касса', 'self_checkout' => 'Касса самообслуживания', default => 'Все каналы' },
            'compare'  => (bool) ($this->params['compare'] ?? true),
            'cur'      => $cur,
            'generated' => now()->format('d.m.Y H:i'),
            'overview' => $overview,
            'products' => $products,
            'self'     => $self,
            'categories' => array_slice($cats['rows'], 0, 40),
            'cat_roots'  => $roots,
            'heat'     => $heat,
            'svg_trend'    => self::img($this->trendSvg($chart['points'], $chart['bucket'], $cur)),
            'svg_cats'     => $roots ? self::img($this->categoriesSvg(array_slice($roots, 0, 10), $cur)) : null,
            'svg_compare'  => $overview['channel_comparison']['rows'] ? self::img($this->compareSvg($overview['channel_comparison']['rows'], $overview['channel_comparison']['bucket'])) : null,
            'svg_share'    => self::img($this->donutSvg($overview['channel_totals'], $cur)),
            'fmt' => new class {
                public function n($v, int $d = 0): string { return number_format((float) $v, $d, ',', "\u{00A0}"); }
                public function q($v): string { return rtrim(rtrim(number_format((float) $v, 3, ',', "\u{00A0}"), '0'), ','); }
                public function pct($v, int $d = 1): string { return $v === null ? '—' : number_format((float) $v, $d, ',', "\u{00A0}") . "\u{00A0}%"; }
                public function sp($v): string { return $v === null ? '—' : ($v > 0 ? '+' : ($v < 0 ? '−' : '')) . number_format(abs((float) $v), 1, ',', "\u{00A0}") . "\u{00A0}%"; }
                public function heat(float $v, float $max): string
                {
                    if ($v <= 0 || $max <= 0) { return 'background:#f3f4f6;color:#9ca3af'; }
                    $t = 0.15 + 0.85 * sqrt($v / $max);
                    // от светло-голубого к насыщенному индиго
                    $r = (int) round(224 - (224 - 67) * $t);
                    $g = (int) round(231 - (231 - 56) * $t);
                    $b = (int) round(255 - (255 - 202) * $t);
                    return "background:rgb($r,$g,$b);color:" . ($t > 0.55 ? '#ffffff' : '#1f2937');
                }
            },
        ];

        return Pdf::loadView('pdf.sales_ranking', $data)->setPaper('a4', 'landscape')->output();
    }

    // ───────────── SVG ─────────────

    private static function img(string $svg): string
    {
        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    private static function date(string $iso): string
    {
        [$y, $m, $d] = explode('-', substr($iso, 0, 10));

        return "$d.$m.$y";
    }

    private static function label(string $key, string $bucket): string
    {
        return match ($bucket) {
            'hour'  => substr($key, 11, 5),
            'month' => substr($key, 5, 2) . '.' . substr($key, 0, 4),
            default => substr($key, 8, 2) . '.' . substr($key, 5, 2),
        };
    }

    private static function axis(float $v): string
    {
        $a = abs($v);
        if ($a >= 1_000_000) { return rtrim(rtrim(number_format($v / 1_000_000, 1, ',', ''), '0'), ',') . ' млн'; }
        if ($a >= 10_000) { return rtrim(rtrim(number_format($v / 1000, 1, ',', ''), '0'), ',') . ' тыс.'; }

        return rtrim(rtrim(number_format($v, 2, ',', ' '), '0'), ',');
    }

    /** @return array{0: float, 1: float} [max, step] */
    private static function scale(float $max, int $ticks = 4): array
    {
        if ($max <= 0) { return [1.0, 0.25]; }
        $raw  = $max / $ticks;
        $pow  = 10 ** floor(log10($raw));
        $frac = $raw / $pow;
        $step = ($frac <= 1 ? 1 : ($frac <= 2 ? 2 : ($frac <= 2.5 ? 2.5 : ($frac <= 5 ? 5 : 10)))) * $pow;

        return [$step * ceil($max / $step), $step];
    }

    private function open(int $w, int $h): string
    {
        return '<svg xmlns="http://www.w3.org/2000/svg" width="' . $w . '" height="' . $h . '" viewBox="0 0 ' . $w . ' ' . $h . '">'
            . '<rect width="' . $w . '" height="' . $h . '" fill="#ffffff"/>';
    }

    private function text(float $x, float $y, string $t, int $size = 11, string $fill = self::MUTED, string $anchor = 'start', bool $bold = false): string
    {
        return '<text x="' . round($x, 1) . '" y="' . round($y, 1) . '" font-family="DejaVu Sans" font-size="' . $size . '" fill="' . $fill . '" text-anchor="' . $anchor . '"' . ($bold ? ' font-weight="bold"' : '') . '>'
            . htmlspecialchars($t, ENT_XML1) . '</text>';
    }

    /** Динамика: стековые столбцы «обычная касса / самообслуживание», выручка. */
    private function trendSvg(array $points, string $bucket, string $cur): string
    {
        $W = 1000; $H = 400; $ml = 64; $mr = 12; $mt = 14; $mb = 30;
        $n = max(count($points), 1);
        $max = 0;
        foreach ($points as $p) { $max = max($max, $p['cashier_revenue'] + $p['self_revenue']); }
        [$top, $step] = self::scale($max);
        $pw = $H - $mt - $mb;
        $y = fn (float $v) => $mt + $pw - ($v / $top) * $pw;
        $band = ($W - $ml - $mr) / $n;
        $bw = max(2, min($band * 0.7, 34));

        $s = $this->open($W, $H);
        for ($t = 0; $t <= $top + 1e-9; $t += $step) {
            $s .= '<line x1="' . $ml . '" x2="' . ($W - $mr) . '" y1="' . round($y($t), 1) . '" y2="' . round($y($t), 1) . '" stroke="' . self::GRID . '"/>'
                . $this->text($ml - 8, $y($t) + 4, self::axis($t), 10, self::MUTED, 'end');
        }
        $every = max(1, (int) ceil($n / floor(($W - $ml - $mr) / 52)));
        foreach ($points as $i => $p) {
            $cx = $ml + ($i + 0.5) * $band;
            $c = $p['cashier_revenue']; $sv = $p['self_revenue'];
            $s .= '<rect x="' . round($cx - $bw / 2, 1) . '" y="' . round($y($c), 1) . '" width="' . round($bw, 1) . '" height="' . round(max(0, $y(0) - $y($c)), 1) . '" fill="' . self::CASHIER . '"/>';
            $s .= '<rect x="' . round($cx - $bw / 2, 1) . '" y="' . round($y($c + $sv), 1) . '" width="' . round($bw, 1) . '" height="' . round(max(0, $y($c) - $y($c + $sv)), 1) . '" fill="' . self::SELF . '"/>';
            if ($i % $every === 0) { $s .= $this->text($cx, $H - 10, self::label($p['bucket'], $bucket), 10, self::MUTED, 'middle'); }
        }

        return $s . '</svg>';
    }

    /** Горизонтальные столбцы категорий, каждая делится на кассу и самообслуживание. */
    private function categoriesSvg(array $rows, string $cur): string
    {
        $W = 1000; $rowH = 30; $H = 14 + count($rows) * $rowH; $ml = 210; $mr = 130;
        $max = max(1, ...array_map(fn ($r) => $r['revenue'], $rows));
        $s = $this->open($W, $H);
        foreach ($rows as $i => $r) {
            $y = 10 + $i * $rowH;
            $full = ($W - $ml - $mr) * ($r['revenue'] / $max);
            $selfW = $r['revenue'] > 0 ? $full * ($r['ss_revenue'] / $r['revenue']) : 0;
            $name = mb_strlen($r['name']) > 28 ? mb_substr($r['name'], 0, 27) . '…' : $r['name'];
            $s .= $this->text($ml - 10, $y + 16, $name, 12, self::INK, 'end');
            $s .= '<rect x="' . $ml . '" y="' . $y . '" width="' . round($full - $selfW, 1) . '" height="20" fill="' . self::CASHIER . '"/>';
            $s .= '<rect x="' . round($ml + $full - $selfW, 1) . '" y="' . $y . '" width="' . round($selfW, 1) . '" height="20" fill="' . self::SELF . '"/>';
            $s .= $this->text($ml + $full + 8, $y + 15, number_format($r['revenue'], 0, ',', ' ') . ' ' . $cur, 11, self::INK);
        }

        return $s . '</svg>';
    }

    /** Сравнение каналов по неделям/месяцам: парные столбцы + линия доли самообслуживания. */
    private function compareSvg(array $rows, string $bucket): string
    {
        $W = 1000; $H = 240; $ml = 64; $mr = 48; $mt = 14; $mb = 30;
        $n = max(count($rows), 1);
        $max = 0;
        foreach ($rows as $r) { $max = max($max, $r['cashier_revenue'], $r['self_revenue']); }
        [$top, $step] = self::scale($max);
        $pw = $H - $mt - $mb;
        $y = fn (float $v) => $mt + $pw - ($v / $top) * $pw;
        $yp = fn (float $p) => $mt + $pw - ($p / 100) * $pw;
        $band = ($W - $ml - $mr) / $n;
        $bw = max(2, min($band * 0.32, 26));

        $s = $this->open($W, $H);
        for ($t = 0; $t <= $top + 1e-9; $t += $step) {
            $s .= '<line x1="' . $ml . '" x2="' . ($W - $mr) . '" y1="' . round($y($t), 1) . '" y2="' . round($y($t), 1) . '" stroke="' . self::GRID . '"/>'
                . $this->text($ml - 8, $y($t) + 4, self::axis($t), 10, self::MUTED, 'end');
        }
        foreach ([0, 50, 100] as $p) { $s .= $this->text($W - $mr + 8, $yp($p) + 4, $p . '%', 10, self::LINE, 'start', true); }
        $pts = [];
        $every = max(1, (int) ceil($n / floor(($W - $ml - $mr) / 52)));
        foreach ($rows as $i => $r) {
            $cx = $ml + ($i + 0.5) * $band;
            $s .= '<rect x="' . round($cx - $bw - 1, 1) . '" y="' . round($y($r['cashier_revenue']), 1) . '" width="' . round($bw, 1) . '" height="' . round(max(0, $y(0) - $y($r['cashier_revenue'])), 1) . '" fill="' . self::CASHIER . '"/>';
            $s .= '<rect x="' . round($cx + 1, 1) . '" y="' . round($y($r['self_revenue']), 1) . '" width="' . round($bw, 1) . '" height="' . round(max(0, $y(0) - $y($r['self_revenue'])), 1) . '" fill="' . self::SELF . '"/>';
            $pts[] = round($cx, 1) . ',' . round($yp($r['self_share_pct']), 1);
            if ($i % $every === 0) { $s .= $this->text($cx, $H - 10, self::label($r['bucket'], $bucket), 10, self::MUTED, 'middle'); }
        }
        $s .= '<polyline points="' . implode(' ', $pts) . '" fill="none" stroke="' . self::LINE . '" stroke-width="3"/>';
        foreach ($pts as $pt) { [$px, $py] = explode(',', $pt); $s .= '<circle cx="' . $px . '" cy="' . $py . '" r="4" fill="' . self::LINE . '"/>'; }

        return $s . '</svg>';
    }

    /** Кольцо: доля выручки по каналам. */
    private function donutSvg(array $totals, string $cur): string
    {
        $a = (float) $totals['cashier']['revenue']; $b = (float) $totals['self_checkout']['revenue'];
        $sum = max($a + $b, 0.0001);
        $W = 340; $H = 340; $cx = 100; $cy = 150; $r = 70; $sw = 28;
        $circ = 2 * M_PI * $r;
        $la = $circ * $a / $sum; $lb = $circ * $b / $sum;
        $s = $this->open($W, $H);
        $s .= '<circle cx="' . $cx . '" cy="' . $cy . '" r="' . $r . '" fill="none" stroke="' . self::CASHIER . '" stroke-width="' . $sw . '" stroke-dasharray="' . round($la, 2) . ' ' . round($circ, 2) . '" transform="rotate(-90 ' . $cx . ' ' . $cy . ')"/>';
        $s .= '<circle cx="' . $cx . '" cy="' . $cy . '" r="' . $r . '" fill="none" stroke="' . self::SELF . '" stroke-width="' . $sw . '" stroke-dasharray="' . round($lb, 2) . ' ' . round($circ, 2) . '" stroke-dashoffset="' . round(-$la, 2) . '" transform="rotate(-90 ' . $cx . ' ' . $cy . ')"/>';
        $s .= $this->text($cx, $cy + 6, round($b / $sum * 100) . '%', 20, self::SELF, 'middle', true);
        $s .= '<rect x="196" y="120" width="12" height="12" fill="' . self::CASHIER . '"/>' . $this->text(214, 131, 'Обычная касса', 11, self::INK);
        $s .= $this->text(214, 147, number_format($a, 0, ',', ' ') . ' ' . $cur, 10, self::MUTED);
        $s .= '<rect x="196" y="162" width="12" height="12" fill="' . self::SELF . '"/>' . $this->text(214, 173, 'Самообслуживание', 11, self::INK);
        $s .= $this->text(214, 189, number_format($b, 0, ',', ' ') . ' ' . $cur, 10, self::MUTED);

        return $s . '</svg>';
    }
}
