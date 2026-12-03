<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use App\Models\Item;
use App\Models\AppOwnerUser;
use App\Models\SearchHistory;
use App\Models\ItemSubcategory;

class SearchController extends Controller
{
    // ── Public: GET /search ────────────────────────────────────────────────
    public function search(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'q'        => 'required|string|min:1|max:200',
            'lat'      => 'nullable|numeric',
            'lng'      => 'nullable|numeric',
            'user_id'  => 'nullable|exists:app_users,id',
            'per_page' => 'nullable|integer|min:1|max:30',
            'page'     => 'nullable|integer|min:1',
        ]);
        if ($validator->fails()) return response()->json(['status' => false, 'errors' => $validator->errors()], 422);

        $q   = trim($request->q);
        $lat = (float) $request->lat;
        $lng = (float) $request->lng;

        $an = self::analyzeQuery($q);

        // Ranked results are cached per query + geo bucket.
        $cacheKey = 'search:' . md5(strtolower($q) . '|' . round($lat, 3) . '|' . round($lng, 3));
        $payload  = Cache::remember($cacheKey, now()->addMinutes(10), function () use ($an, $q, $lat, $lng) {
            return self::rankAll($an, $q, $lat, $lng);
        });

        $page    = max(1, (int) $request->get('page', 1));
        $perPage = min(30, max(1, (int) $request->get('per_page', 20)));
        $allItems = $payload['items'];
        $total    = count($allItems);
        $pageItems = array_slice($allItems, ($page - 1) * $perPage, $perPage);

        $paginator = new LengthAwarePaginator($pageItems, $total, $perPage, $page, [
            'path'  => $request->url(),
            'query' => $request->query(),
        ]);

        if ($request->filled('user_id')) {
            SearchHistory::create([
                'user_id'      => $request->user_id,
                'query'        => $q,
                'result_count' => $total + count($payload['shops']),
            ]);
        }

        return response()->json([
            'status' => true,
            'data'   => [
                'shops'         => $payload['shops'],
                'items'         => $paginator,
                'subcategories' => $payload['subcategories'],
            ],
        ]);
    }

    // ── Public: GET /search/suggestions ────────────────────────────────────
    public function suggestions(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'q'       => 'required|string|min:2|max:100',
            'lat'     => 'nullable|numeric',
            'lng'     => 'nullable|numeric',
            'user_id' => 'nullable|exists:app_users,id',
        ]);
        if ($validator->fails()) return response()->json(['status' => false, 'errors' => $validator->errors()], 422);

        $q  = trim($request->q);
        $an = self::analyzeQuery($q);

        $cacheKey = 'suggest:' . md5(strtolower($q));
        $payload  = Cache::remember($cacheKey, now()->addMinutes(10), function () use ($an) {
            return self::rankSuggestions($an);
        });

        $recentSearches = [];
        if ($request->filled('user_id')) {
            $recentSearches = SearchHistory::where('user_id', $request->user_id)
                ->where('query', 'LIKE', "$q%")
                ->orderByDesc('created_at')
                ->distinct()
                ->limit(3)
                ->pluck('query');
        }

        return response()->json(['status' => true, 'data' => [
            'shops'           => $payload['shops'],
            'items'           => $payload['items'],
            'subcategories'   => $payload['subcategories'],
            'recent_searches' => $recentSearches,
        ]]);
    }

    public function clearSearchHistory(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), ['user_id' => 'required|exists:app_users,id']);
        if ($validator->fails()) return response()->json(['status' => false, 'errors' => $validator->errors()], 422);
        SearchHistory::where('user_id', $request->user_id)->delete();
        return response()->json(['status' => true, 'message' => 'Search history cleared']);
    }

    // ═══════════════════════════════════════════════════════════════════════
    //  SEARCH ENGINE
    // ═══════════════════════════════════════════════════════════════════════

    /** Units / numeric tokens pulled out of the query so they don't dilute name matching. */
    private const UNIT_TOKENS = [
        'kg', 'kgs', 'g', 'gm', 'gms', 'gram', 'grams', 'l', 'ltr', 'ltrs',
        'liter', 'litre', 'litres', 'ml', 'pc', 'pcs', 'piece', 'pieces',
        'box', 'boxes', 'dozen', 'pack', 'packs', 'half', 'quarter', 'full',
        'plate', 'bowl', 'tin', 'jar', 'bag', 'pouch',
    ];

    /** Canonical spelling → common variants (spelling tolerance + synonyms). */
    private const ALIAS_GROUPS = [
        'laddu'      => ['laddu', 'laddoo', 'ladoo', 'ladu', 'laddhus'],
        'burfi'      => ['burfi', 'barfi', 'barfee'],
        'jalebi'     => ['jalebi', 'jalebee', 'jalebeb'],
        'halwa'      => ['halwa', 'hava', 'halva'],
        'peda'       => ['peda', 'petha', 'pewda'],
        'kheer'      => ['kheer', 'kheer', 'khir'],
        'samosa'     => ['samosa', 'samosas'],
        'rasgulla'   => ['rasgulla', 'rasgullas', 'rosogolla'],
        'gulabjamun' => ['gulabjamun', 'gulab', 'jamun', 'gulabjamuns'],
        'kulfi'      => ['kulfi', 'qulfi'],
        'chikki'     => ['chikki', 'chakki'],
        'mathri'     => ['mathri', 'mathari'],
        'namkeen'    => ['namkeen', 'namkin', 'namkinen'],
        'cake'       => ['cake', 'cakes'],
        'pastry'     => ['pastry', 'pastries'],
        'cookie'     => ['cookie', 'cookies', 'biscuit', 'biscuits'],
        'bread'      => ['bread', 'breads'],
        'biryani'    => ['biryani', 'biriyani', 'biryani'],
        'paneer'     => ['paneer', 'panir'],
        'chole'      => ['chole', 'chhole', 'chana'],
        'dal'        => ['dal', 'daal', 'dhal'],
        'roti'       => ['roti', 'rotis', 'chapati', 'chapati'],
        'idli'       => ['idli', 'idlis'],
        'dosa'       => ['dosa', 'dosas'],
        'vada'       => ['vada', 'wada'],
        'pavbhaji'   => ['pavbhaji', 'pav', 'bhaji'],
        'manchurian' => ['manchurian', 'manchurian'],
        'chowmein'   => ['chowmein', 'chowmin', 'noodles'],
        'pizza'      => ['pizza', 'pizzas'],
        'burger'     => ['burger', 'burgers'],
        'sandwich'   => ['sandwich', 'sandwiches'],
        'momo'       => ['momo', 'momos', 'momos'],
        'shake'      => ['shake', 'shakes', 'smoothie'],
        'juice'      => ['juice', 'juices'],
        'lassi'      => ['lassi', 'lassy'],
        'tea'        => ['tea', 'chai'],
        'coffee'     => ['coffee', 'coffees'],
        'sweet'      => ['sweet', 'sweets', 'mithai', 'mitai'],
        'snack'      => ['snack', 'snacks', 'namkeen'],
    ];

    private static array $aliasIndex = [];

    private static function aliasIndex(): array
    {
        if (self::$aliasIndex) return self::$aliasIndex;
        foreach (self::ALIAS_GROUPS as $canon => $variants) {
            foreach ($variants as $v) self::$aliasIndex[$v] = $canon;
        }
        return self::$aliasIndex;
    }

    /** Lowercase, strip punctuation, collapse whitespace. */
    private static function normalize(string $s): string
    {
        $s = strtolower($s);
        $s = str_replace(["\u{2019}", "\u{2018}", "'"], '', $s);
        $s = preg_replace('/[^a-z0-9]+/', ' ', $s);
        return trim(preg_replace('/\s+/', ' ', (string) $s));
    }

    /** Map a word to its canonical spelling (handles laddoo→laddu etc.). */
    private static function canon(string $w): string
    {
        $idx = self::aliasIndex();
        $w   = strtolower($w);
        if (isset($idx[$w])) return $idx[$w];
        $singular = preg_replace('/s$/', '', $w);
        if ($singular !== null && isset($idx[$singular])) return $idx[$singular];
        return $w;
    }

    private static function variantsOf(string $canon): array
    {
        foreach (self::ALIAS_GROUPS as $c => $variants) {
            if ($c === $canon) return $variants;
        }
        return [$canon];
    }

    /** Tokenize query → name tokens, weight tokens, and expanded alias set. */
    private static function analyzeQuery(string $q): array
    {
        $norm = self::normalize($q);
        $raw  = $norm === '' ? [] : explode(' ', $norm);

        $nameTokens  = [];
        $weightTokens = [];
        foreach ($raw as $t) {
            if ($t === '') continue;
            if (is_numeric($t) || in_array($t, self::UNIT_TOKENS, true)) {
                $weightTokens[] = $t;
            } else {
                $nameTokens[] = $t;
            }
        }

        // Query was only numbers/units (e.g. "1 kg") → fall back to raw tokens.
        if ($nameTokens === []) {
            $nameTokens = $raw;
            $weightTokens = [];
        }

        $expanded = [];
        foreach ($nameTokens as $t) {
            $c = self::canon($t);
            $expanded[] = $t;
            $expanded[] = $c;
            foreach (self::variantsOf($c) as $v) $expanded[] = $v;
        }
        $expanded = array_values(array_unique(array_filter($expanded)));

        return [
            'norm'         => $norm,
            'nameTokens'   => $nameTokens,
            'weightTokens' => array_values(array_unique($weightTokens)),
            'expanded'     => $expanded,
            'nameNorm'     => implode(' ', $nameTokens),
        ];
    }

    /**
     * Match score of a single item/description word against a query token.
     * exact=1.0, prefix=0.75, fuzzy(edit distance 1)=0.6, contains=0.5
     */
    private static function wordScore(string $word, string $tokenCanon): float
    {
        $wc = self::canon($word);
        if ($wc === $tokenCanon) return 1.0;
        if (strlen($tokenCanon) >= 3 && (str_starts_with($wc, $tokenCanon) || str_starts_with($tokenCanon, $wc))) return 0.75;
        if (strlen($tokenCanon) >= 4 && strlen($wc) >= 4 && levenshtein($wc, $tokenCanon) <= 1) return 0.6;
        if (strlen($tokenCanon) >= 3 && str_contains($wc, $tokenCanon)) return 0.5;
        return 0.0;
    }

    /** Score a serialized item array against the analyzed query. */
    private static function scoreItem(array $item, array $an): float
    {
        $name     = strtolower($item['item_name'] ?? '');
        $desc     = strtolower($item['description'] ?? '');
        $subName  = strtolower($item['subcategory']['name'] ?? '');
        $catName  = strtolower($item['category']['category_name'] ?? '');
        $weight   = strtolower(($item['weight_or_piece'] ?? '') . ' ' . ($item['default_variant']['label'] ?? ''));

        $nameWords = preg_split('/\s+/', $name) ?: [];
        $restWords = array_merge(
            preg_split('/\s+/', $desc) ?: [],
            preg_split('/\s+/', $subName) ?: [],
            preg_split('/\s+/', $catName) ?: [],
        );

        $nameTokens = $an['nameTokens'];
        $score = 0.0;
        foreach ($nameTokens as $t) {
            $tc      = self::canon($t);
            $bestName = 0.0;
            $bestRest = 0.0;
            foreach ($nameWords as $w) $bestName = max($bestName, self::wordScore($w, $tc));
            foreach ($restWords as $w) $bestRest = max($bestRest, self::wordScore($w, $tc));
            $score += $bestName * 1.0 + $bestRest * 0.5;
        }
        $score = $nameTokens ? $score / count($nameTokens) : 0.0;

        // Full-phrase containment bonus.
        if ($an['nameNorm'] !== '' && str_contains($name, $an['nameNorm'])) $score += 1.5;

        // Subcategory name exactly equals a query token → strong signal.
        foreach ($nameTokens as $t) {
            if ($subName !== '' && self::canon($t) === self::canon($subName)) { $score += 1.0; break; }
        }

        // Weight / unit match bonus.
        if ($an['weightTokens'] && $weight !== '') {
            foreach ($an['weightTokens'] as $wt) {
                if (strlen($wt) >= 1 && str_contains($weight, $wt)) { $score += 0.3; break; }
            }
        }

        return $score;
    }

    private static function scoreShop(array $shop, array $an): float
    {
        $hay = strtolower(($shop['restaurant_name'] ?? '') . ' ' . ($shop['city'] ?? ''));
        $words = preg_split('/\s+/', $hay) ?: [];
        $best = 0.0;
        foreach ($an['nameTokens'] as $t) {
            $tc = self::canon($t);
            foreach ($words as $w) $best = max($best, self::wordScore($w, $tc));
        }
        return $best;
    }

    private static function haversine(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        return $r * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    /** Rank shops + items + subcategories for the whole result set. */
    private static function rankAll(array $an, string $q, float $lat, float $lng): array
    {
        $expanded = $an['expanded'];

        // ── Items ────────────────────────────────────────────────────────
        $candidates = Item::with([
                'owner:shop_id,restaurant_name,city',
                'defaultVariant:id,item_id,label,price,offer_price,is_default',
                'subcategory:id,name',
                'category:id,category_name',
            ])
            ->where('status', 'active')
            ->where(function ($qq) use ($expanded) {
                foreach ($expanded as $t) {
                    $qq->orWhere('item_name', 'LIKE', "%$t%")
                       ->orWhere('description', 'LIKE', "%$t%");
                }
                $qq->orWhereHas('subcategory', function ($q3) use ($expanded) {
                    foreach ($expanded as $t) $q3->orWhere('name', 'LIKE', "%$t%");
                });
                $qq->orWhereHas('category', function ($q4) use ($expanded) {
                    foreach ($expanded as $t) $q4->orWhere('category_name', 'LIKE', "%$t%");
                });
            })
            ->limit(500)
            ->get()
            ->toArray();

        $scoredItems = [];
        foreach ($candidates as $item) {
            $s = self::scoreItem($item, $an);
            if ($s >= 0.35) $scoredItems[] = ['score' => $s, 'item' => $item];
        }
        usort($scoredItems, fn ($a, $b) => $b['score'] <=> $a['score']);
        $items = array_map(fn ($r) => $r['item'], array_slice($scoredItems, 0, 200));

        // ── Shops ────────────────────────────────────────────────────────
        $shopRows = AppOwnerUser::select('shop_id', 'restaurant_name', 'city', 'state', 'status', 'latitude', 'longitude')
            ->where('status', 'active')
            ->where(function ($qq) use ($expanded) {
                foreach ($expanded as $t) {
                    $qq->orWhere('restaurant_name', 'LIKE', "%$t%")
                       ->orWhere('city', 'LIKE', "%$t%");
                }
            })
            ->limit(80)
            ->get()
            ->toArray();

        $scoredShops = [];
        foreach ($shopRows as $shop) {
            $s = self::scoreShop($shop, $an);
            if ($s <= 0) continue;
            $dist = null;
            if ($lat && $lng && isset($shop['latitude'], $shop['longitude'])) {
                $dist = self::haversine($lat, $lng, (float) $shop['latitude'], (float) $shop['longitude']);
                if ($dist > 20) continue;
            }
            $scoredShops[] = ['score' => $s, 'dist' => $dist, 'shop' => $shop];
        }
        usort($scoredShops, function ($a, $b) {
            if (abs($a['score'] - $b['score']) > 0.01) return $b['score'] <=> $a['score'];
            $da = $a['dist'] ?? PHP_INT_MAX;
            $db = $b['dist'] ?? PHP_INT_MAX;
            return $da <=> $db;
        });
        $shops = array_map(fn ($r) => $r['shop'], array_slice($scoredShops, 0, 10));

        // ── Subcategories ────────────────────────────────────────────────
        $subs = ItemSubcategory::with('category:id,category_name')
            ->where('status', 1)
            ->where(function ($qq) use ($expanded) {
                foreach ($expanded as $t) $qq->orWhere('name', 'LIKE', "%$t%");
            })
            ->limit(40)
            ->get();

        $scoredSubs = [];
        foreach ($subs as $s) {
            $name = strtolower($s->name);
            $score = 0.0;
            foreach ($an['nameTokens'] as $t) {
                foreach (preg_split('/\s+/', $name) ?: [] as $w) {
                    $score = max($score, self::wordScore($w, self::canon($t)));
                }
                if (self::canon($t) === self::canon($name)) $score += 1.0;
            }
            if ($score <= 0) continue;
            $scoredSubs[] = ['score' => $score, 'sub' => $s];
        }
        usort($scoredSubs, fn ($a, $b) => $b['score'] <=> $a['score']);

        $subcategories = array_map(fn ($r) => [
            'id'            => $r['sub']->id,
            'name'          => $r['sub']->name,
            'slug'          => $r['sub']->slug,
            'image'         => $r['sub']->image,
            'image_url'     => $r['sub']->image_url,
            'category_id'   => $r['sub']->category_id,
            'category_name' => $r['sub']->category?->category_name,
        ], array_slice($scoredSubs, 0, 10));

        return [
            'shops'         => $shops,
            'items'         => $items,
            'subcategories' => $subcategories,
        ];
    }

    /** Ranked suggestions for type-ahead. */
    private static function rankSuggestions(array $an): array
    {
        $expanded = $an['expanded'];

        $itemRows = Item::where('status', 'active')
            ->where(function ($qq) use ($expanded) {
                foreach ($expanded as $t) $qq->orWhere('item_name', 'LIKE', "%$t%");
            })
            ->select('id', 'item_name')
            ->limit(60)
            ->get()
            ->toArray();

        $scoredItems = [];
        foreach ($itemRows as $row) {
            $name = strtolower($row['item_name']);
            $score = 0.0;
            foreach ($an['nameTokens'] as $t) {
                foreach (preg_split('/\s+/', $name) ?: [] as $w) {
                    $score = max($score, self::wordScore($w, self::canon($t)));
                }
            }
            if ($score <= 0) continue;
            $scoredItems[] = ['score' => $score, 'row' => ['id' => $row['id'], 'name' => $row['item_name'], 'type' => 'item']];
        }
        usort($scoredItems, fn ($a, $b) => $b['score'] <=> $a['score']);

        $shopRows = AppOwnerUser::where('status', 'active')
            ->where(function ($qq) use ($expanded) {
                foreach ($expanded as $t) $qq->orWhere('restaurant_name', 'LIKE', "%$t%");
            })
            ->select('shop_id as id', 'restaurant_name as name')
            ->limit(40)
            ->get()
            ->toArray();

        $scoredShops = [];
        foreach ($shopRows as $row) {
            $s = self::scoreShop($row, $an);
            if ($s <= 0) continue;
            $row['type'] = 'shop';
            $scoredShops[] = ['score' => $s, 'row' => $row];
        }
        usort($scoredShops, fn ($a, $b) => $b['score'] <=> $a['score']);

        $subRows = ItemSubcategory::where('status', 1)
            ->where(function ($qq) use ($expanded) {
                foreach ($expanded as $t) $qq->orWhere('name', 'LIKE', "%$t%");
            })
            ->select('id', 'name')
            ->limit(40)
            ->get()
            ->toArray();

        $scoredSubs = [];
        foreach ($subRows as $row) {
            $name = strtolower($row['name']);
            $score = 0.0;
            foreach ($an['nameTokens'] as $t) {
                foreach (preg_split('/\s+/', $name) ?: [] as $w) {
                    $score = max($score, self::wordScore($w, self::canon($t)));
                }
                if (self::canon($t) === self::canon($name)) $score += 1.0;
            }
            if ($score <= 0) continue;
            $row['type'] = 'subcategory';
            $scoredSubs[] = ['score' => $score, 'row' => $row];
        }
        usort($scoredSubs, fn ($a, $b) => $b['score'] <=> $a['score']);

        return [
            'shops'         => array_slice(array_map(fn ($r) => $r['row'], $scoredShops), 0, 4),
            'items'         => array_slice(array_map(fn ($r) => $r['row'], $scoredItems), 0, 6),
            'subcategories' => array_slice(array_map(fn ($r) => $r['row'], $scoredSubs), 0, 4),
        ];
    }
}
