<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Поиск по тексту без учёта регистра и с опечатками, работающий с русскими
 * и кыргызскими буквами.
 *
 * Почему не ilike / pg_trgm: база создана с локалью C. В ней lower()/ilike
 * меняют регистр только у латиницы («цемент» не находил «Цемент»), а pg_trgm
 * вообще не видит кириллицу (show_trgm('краска') = {}), поэтому поиск с
 * опечаткой по-русски возвращал пусто. Здесь регистр приводится через
 * translate() по явному алфавиту — от локали это не зависит, — а опечатки
 * ловятся расстоянием Левенштейна по словам, посчитанным в PHP.
 */
class TextSearch
{
    private const UPPER = 'АБВГДЕЁЖЗИЙКЛМНОПРСТУФХЦЧШЩЪЫЬЭЮЯҢӨҮёABCDEFGHIJKLMNOPQRSTUVWXYZ';
    private const LOWER = 'абвгдеежзийклмнопрстуфхцчшщъыьэюяңөүеabcdefghijklmnopqrstuvwxyz';

    /** Нормализованная форма запроса: нижний регистр, ё → е, лишние пробелы убраны. */
    public static function normalize(string $text): string
    {
        $text = mb_strtolower(trim($text), 'UTF-8');
        $text = str_replace('ё', 'е', $text);

        return preg_replace('/\s+/u', ' ', $text);
    }

    /** SQL-выражение: колонка в той же нормализованной форме. */
    public static function column(string $column): string
    {
        self::ensureSqliteFunction();

        // «Ё» и «ё» в LOWER стоят напротив «е»: как и в normalize(), ё = е
        return "translate(COALESCE({$column}, ''), '" . self::UPPER . "', '" . self::LOWER . "')";
    }

    /**
     * Условие «колонка содержит текст» без учёта регистра.
     *
     * @param EloquentBuilder|QueryBuilder $query
     */
    public static function whereContains($query, string $column, string $text, string $boolean = 'and')
    {
        return $query->whereRaw(
            self::column($column) . ' LIKE ?',
            ['%' . self::normalize($text) . '%'],
            $boolean
        );
    }

    /** @param EloquentBuilder|QueryBuilder $query */
    public static function orWhereContains($query, string $column, string $text)
    {
        return self::whereContains($query, $column, $text, 'or');
    }

    /**
     * Товары, похожие на запрос с опечаткой: каждое слово запроса должно
     * совпасть с каким-то словом названия с точностью до 1–2 букв (или быть
     * его началом). Возвращает id лучших совпадений, лучшие первыми.
     *
     * @param array<int|string,string> $names id => название
     * @return int[]
     */
    public static function fuzzyRank(array $names, string $search, int $limit = 200): array
    {
        $queryWords = self::words(self::normalize($search));
        if (! $queryWords) {
            return [];
        }

        $scores = [];
        foreach ($names as $id => $name) {
            $nameWords = self::words(self::normalize((string) $name));
            if (! $nameWords) {
                continue;
            }

            $total = 0;
            foreach ($queryWords as $q) {
                $best = self::bestWordDistance($q, $nameWords);
                if ($best > self::allowedDistance($q)) {
                    continue 2;
                }
                $total += $best;
            }
            $scores[$id] = $total;
        }

        // Меньше опечаток — выше; при равенстве — короче название (точнее)
        uksort($scores, function ($a, $b) use ($scores, $names) {
            return [$scores[$a], mb_strlen((string) $names[$a])] <=> [$scores[$b], mb_strlen((string) $names[$b])];
        });

        return array_map('intval', array_slice(array_keys($scores), 0, $limit));
    }

    /**
     * Упорядочить запрос по списку id (в этом порядке).
     *
     * @param EloquentBuilder|QueryBuilder $query
     */
    public static function orderByIds($query, array $ids, string $column = 'id')
    {
        if (! $ids) {
            return $query;
        }

        $cases = implode(' ', array_map(fn ($i) => 'WHEN ' . (int) $ids[$i] . ' THEN ' . $i, array_keys($ids)));

        return $query->orderByRaw("CASE {$column} {$cases} ELSE " . count($ids) . ' END');
    }

    /**
     * id товаров по запросу: сначала точное вхождение в название/артикул (без
     * учёта регистра), а если ничего нет — похожие названия с опечатками.
     * Нужен там, где поиск идёт через JOIN или связь и нельзя повторить
     * «сначала точно, иначе похоже» прямо в запросе.
     *
     * @return int[]
     */
    public static function productIds(string $search, int $fuzzyLimit = 50): array
    {
        $search = trim($search);
        if ($search === '') {
            return [];
        }

        $ids = \App\Models\Product::query()
            ->where(function ($q) use ($search) {
                self::whereContains($q, 'name', $search);
                self::orWhereContains($q, 'sku', $search);
            })
            ->pluck('id')->map(fn ($i) => (int) $i)->all();

        if ($ids) {
            return $ids;
        }

        return self::fuzzyRank(\App\Models\Product::query()->pluck('name', 'id')->all(), $search, $fuzzyLimit);
    }

    /** Сколько опечаток прощаем слову запроса. */
    private static function allowedDistance(string $word): int
    {
        $len = mb_strlen($word);

        return $len <= 3 ? 0 : ($len <= 6 ? 1 : 2);
    }

    private static function bestWordDistance(string $q, array $nameWords): int
    {
        $qLen = mb_strlen($q);
        $best = PHP_INT_MAX;

        foreach ($nameWords as $w) {
            if (str_starts_with($w, $q)) {
                return 0;
            }
            $best = min($best, self::distance($q, $w));
            // Набрано начало слова с опечаткой: «грунтвк» → «грунтовка»
            if ($qLen >= 5 && mb_strlen($w) > $qLen) {
                $best = min($best, self::distance($q, mb_substr($w, 0, $qLen)));
            }
            if ($best === 0) {
                break;
            }
        }

        return $best;
    }

    /** Расстояние Левенштейна по буквам, а не по байтам (PHP levenshtein() считает байты). */
    public static function distance(string $a, string $b): int
    {
        $a = preg_split('//u', $a, -1, PREG_SPLIT_NO_EMPTY);
        $b = preg_split('//u', $b, -1, PREG_SPLIT_NO_EMPTY);
        $n = count($b);
        if (! $a) {
            return $n;
        }
        if (! $b) {
            return count($a);
        }

        $prev = range(0, $n);
        foreach ($a as $i => $ca) {
            $cur = [$i + 1];
            foreach ($b as $j => $cb) {
                $cur[$j + 1] = min($prev[$j + 1] + 1, $cur[$j] + 1, $prev[$j] + ($ca === $cb ? 0 : 1));
            }
            $prev = $cur;
        }

        return $prev[$n];
    }

    /** @return string[] */
    private static function words(string $text): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
    }

    /** В SQLite (тесты) нет translate() — регистрируем её из PHP. */
    private static function ensureSqliteFunction(): void
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlite') {
            return;
        }

        $pdo = $connection->getPdo();
        static $registered;
        $registered ??= new \WeakMap();
        if (isset($registered[$pdo])) {
            return;
        }

        $pdo->sqliteCreateFunction('translate', function ($text, $from, $to) {
            return strtr((string) $text, array_combine(
                preg_split('//u', (string) $from, -1, PREG_SPLIT_NO_EMPTY),
                preg_split('//u', (string) $to, -1, PREG_SPLIT_NO_EMPTY)
            ));
        }, 3);
        $registered[$pdo] = true;
    }
}
