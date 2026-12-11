<?php

namespace App\Services;

use App\Models\Categoria;
use App\Models\Familia;
use App\Models\Marca;
use App\Models\Modelo;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class DeviceCatalogMatcherService
{
    /**
     * Canonical brand names mapped to their common aliases and Spanish typos.
     *
     * @var array<string, list<string>>
     */
    private const BRAND_ALIASES = [
        'Apple' => ['apple', 'aple', 'appel', 'appple'],
        'Samsung' => ['samsung', 'sansung', 'samsumg', 'samsun', 'samung', 'samsng', 'samsug', 'smasung', 'samgung'],
        'Xiaomi' => ['xiaomi', 'xaomi', 'xiami', 'xiomi', 'shaomi', 'xiaomy', 'xioami', 'xiaom'],
        'Motorola' => ['motorola', 'motorolla', 'motrola', 'motorla', 'mottorola'],
        'Huawei' => ['huawei', 'huawey', 'huawi', 'huaway', 'wawei', 'guawei', 'huwei'],
        'Honor' => ['honor', 'onor', 'honnor'],
        'OPPO' => ['oppo', 'opo', 'opoo'],
        'Realme' => ['realme', 'realmi', 'relme', 'real me'],
        'Vivo' => ['vivo', 'bibo'],
        'OnePlus' => ['oneplus', 'one plus', '1plus'],
        'Google' => ['google', 'gogle', 'googel'],
        'Tecno' => ['tecno', 'tekno', 'tecnno'],
        'Infinix' => ['infinix', 'infinitx', 'infinx', 'infinics'],
        'ZTE' => ['zte'],
        'Nokia' => ['nokia', 'noka', 'nokya'],
        'Sony' => ['sony', 'soni'],
        'LG' => ['lg'],
        'TCL' => ['tcl'],
        'Alcatel' => ['alcatel', 'alkatel', 'alcatell'],
        'Asus' => ['asus', 'assus'],
        'Lenovo' => ['lenovo', 'lenobo'],
        'Nothing' => ['nothing'],
        'HP' => ['hp', 'hewlett packard'],
        'Dell' => ['dell', 'del'],
        'Acer' => ['acer', 'aser'],
        'Nintendo' => ['nintendo', 'nintedo'],
        'PlayStation' => ['playstation', 'play station'],
        'Xbox' => ['xbox', 'x box'],
    ];

    /**
     * Product-line prefixes that unambiguously identify a brand while remaining part of the model name.
     *
     * @var array<string, array{brand: string, canonical_prefix: string}>
     */
    private const PRODUCT_LINE_BRANDS = [
        'iphone' => ['brand' => 'Apple', 'canonical_prefix' => 'iPhone'],
        'ipone' => ['brand' => 'Apple', 'canonical_prefix' => 'iPhone'],
        'ifone' => ['brand' => 'Apple', 'canonical_prefix' => 'iPhone'],
        'iph' => ['brand' => 'Apple', 'canonical_prefix' => 'iPhone'],
        'ipad' => ['brand' => 'Apple', 'canonical_prefix' => 'iPad'],
        'macbook' => ['brand' => 'Apple', 'canonical_prefix' => 'MacBook'],
        'airpods' => ['brand' => 'Apple', 'canonical_prefix' => 'AirPods'],
        'galaxy' => ['brand' => 'Samsung', 'canonical_prefix' => 'Galaxy'],
        'galaxi' => ['brand' => 'Samsung', 'canonical_prefix' => 'Galaxy'],
        'galax' => ['brand' => 'Samsung', 'canonical_prefix' => 'Galaxy'],
        'redmi' => ['brand' => 'Xiaomi', 'canonical_prefix' => 'Redmi'],
        'redmy' => ['brand' => 'Xiaomi', 'canonical_prefix' => 'Redmi'],
        'poco' => ['brand' => 'Xiaomi', 'canonical_prefix' => 'Poco'],
        'moto' => ['brand' => 'Motorola', 'canonical_prefix' => 'Moto'],
        'pixel' => ['brand' => 'Google', 'canonical_prefix' => 'Pixel'],
        'xperia' => ['brand' => 'Sony', 'canonical_prefix' => 'Xperia'],
        'spark' => ['brand' => 'Tecno', 'canonical_prefix' => 'Spark'],
        'camon' => ['brand' => 'Tecno', 'canonical_prefix' => 'Camon'],
        'zenfone' => ['brand' => 'Asus', 'canonical_prefix' => 'Zenfone'],
        'ps4' => ['brand' => 'PlayStation', 'canonical_prefix' => 'PS4'],
        'ps5' => ['brand' => 'PlayStation', 'canonical_prefix' => 'PS5'],
    ];

    /**
     * Leading conversational filler phrases customers often type before the device name.
     *
     * @var list<string>
     */
    private const LEADING_NOISE_PATTERNS = [
        '/^(?:hola[,!\s]*)?(?:tengo|es|mi|el|la|un|una|equipo|celular|telefono|teléfono|movil|móvil|dispositivo|marca|modelo|para|de)\b[\s:,-]*/iu',
    ];

    /**
     * Token-level casing rules for clean display names of phone models.
     *
     * @var array<string, string>
     */
    private const MODEL_TOKEN_CASING = [
        'iphone' => 'iPhone',
        'ipad' => 'iPad',
        'macbook' => 'MacBook',
        'airpods' => 'AirPods',
        'galaxy' => 'Galaxy',
        'redmi' => 'Redmi',
        'poco' => 'Poco',
        'moto' => 'Moto',
        'pixel' => 'Pixel',
        'pro' => 'Pro',
        'max' => 'Max',
        'plus' => 'Plus',
        'ultra' => 'Ultra',
        'lite' => 'Lite',
        'mini' => 'Mini',
        'note' => 'Note',
        'edge' => 'Edge',
        'fold' => 'Fold',
        'flip' => 'Flip',
        'prime' => 'Prime',
        'play' => 'Play',
        'power' => 'Power',
        'neo' => 'Neo',
        'fe' => 'FE',
        'se' => 'SE',
        'xl' => 'XL',
        'gt' => 'GT',
        'xr' => 'XR',
        'xs' => 'XS',
        '5g' => '5G',
        '4g' => '4G',
        'lte' => 'LTE',
        'nfc' => 'NFC',
        'ps4' => 'PS4',
        'ps5' => 'PS5',
    ];

    /**
     * Resolve a raw device string (e.g. "sansung s23 ultra" or "ipone 13 pro") against the
     * company's Marcas and Modelos catalog, optionally auto-creating normalized entries when
     * no exact or fuzzy match exists.
     *
     * @return array{
     *     raw_device: string,
     *     cleaned_device: string,
     *     marca_id: ?int,
     *     marca_nombre: ?string,
     *     marca_match_type: string,
     *     marca_created: bool,
     *     modelo_id: ?int,
     *     modelo_nombre: ?string,
     *     modelo_match_type: string,
     *     modelo_created: bool,
     *     device_normalized: string,
     *     catalog_auto_created: bool,
     *     suggestions: array{marcas: list<array{id: int, nombre: string, score: int}>, modelos: list<array{id: int, nombre: string, marca_id: int, score: int}>}
     * }
     */
    public function resolveDevice(
        string $rawDevice,
        int $empresaId,
        ?int $sucursalId = null,
        bool $autoCreate = true,
    ): array {
        $cleaned = $this->stripConversationalNoise($rawDevice);
        $result = [
            'raw_device' => trim($rawDevice),
            'cleaned_device' => $cleaned,
            'marca_id' => null,
            'marca_nombre' => null,
            'marca_match_type' => 'unmatched',
            'marca_created' => false,
            'modelo_id' => null,
            'modelo_nombre' => null,
            'modelo_match_type' => 'unmatched',
            'modelo_created' => false,
            'device_normalized' => $cleaned,
            'catalog_auto_created' => false,
            'suggestions' => [
                'marcas' => [],
                'modelos' => [],
            ],
        ];

        if ($cleaned === '' || mb_strlen($cleaned) < 2) {
            return $result;
        }

        $marcas = Marca::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->orderBy('nombre')
            ->get();

        $brandDetection = $this->detectBrandAndModelText($cleaned, $marcas);
        $matchedMarca = $brandDetection['marca'];
        $marcaMatchType = $brandDetection['match_type'];
        $modelText = $brandDetection['model_text'];
        $canonicalBrandName = $brandDetection['canonical_brand_name'];

        // Build brand suggestions for UI review
        $result['suggestions']['marcas'] = $this->findSimilarBrands(
            $canonicalBrandName ?: ($brandDetection['brand_candidate'] ?: $cleaned),
            $marcas,
            5
        );

        // Auto-create brand if missing and allowed
        if (! $matchedMarca && $autoCreate && $canonicalBrandName !== null && mb_strlen($canonicalBrandName) >= 2) {
            $matchedMarca = $this->findOrCreateBrand($canonicalBrandName, $empresaId, $sucursalId, $marcas);
            $marcaMatchType = $matchedMarca->wasRecentlyCreated ? 'created' : 'exact';
            $result['marca_created'] = $matchedMarca->wasRecentlyCreated;
        }

        if ($matchedMarca) {
            $result['marca_id'] = (int) $matchedMarca->id;
            $result['marca_nombre'] = (string) $matchedMarca->nombre;
            $result['marca_match_type'] = $marcaMatchType;

            $modelos = Modelo::withoutGlobalScopes()
                ->where('empresa_id', $empresaId)
                ->where('marca_id', $matchedMarca->id)
                ->orderBy('nombre_comercial')
                ->get();

            $formattedModel = $this->formatModelDisplayName($modelText);

            if ($formattedModel !== '' && mb_strlen($formattedModel) >= 2) {
                $modelMatch = $this->matchModelInCollection($formattedModel, $modelos);
                $matchedModelo = $modelMatch['modelo'];
                $modeloMatchType = $modelMatch['match_type'];

                $result['suggestions']['modelos'] = $this->findSimilarModels($formattedModel, $modelos, 5);

                if (! $matchedModelo && $autoCreate) {
                    $matchedModelo = $this->findOrCreateModel(
                        $matchedMarca,
                        $formattedModel,
                        $empresaId,
                        $sucursalId,
                        $modelos
                    );
                    $modeloMatchType = $matchedModelo->wasRecentlyCreated ? 'created' : 'exact';
                    $result['modelo_created'] = $matchedModelo->wasRecentlyCreated;
                }

                if ($matchedModelo) {
                    $result['modelo_id'] = (int) $matchedModelo->id;
                    $result['modelo_nombre'] = (string) $matchedModelo->nombre_comercial;
                    $result['modelo_match_type'] = $modeloMatchType;
                }
            }
        }

        $normalizedParts = array_filter([
            $result['marca_nombre'],
            $result['modelo_nombre'] ?: ($modelText !== '' ? $this->formatModelDisplayName($modelText) : null),
        ]);
        if ($normalizedParts !== []) {
            $result['device_normalized'] = implode(' ', $normalizedParts);
        }

        $result['catalog_auto_created'] = $result['marca_created'] || $result['modelo_created'];

        return $result;
    }

    /**
     * Find or create a brand safely without duplicates (case/accent/whitespace insensitive).
     */
    public function findOrCreateBrand(
        string $name,
        int $empresaId,
        ?int $sucursalId = null,
        ?Collection $existingBrands = null,
    ): Marca {
        $canonical = $this->canonicalizeBrandName($name);
        $brands = $existingBrands ?? Marca::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->get();

        $targetKey = $this->compactKey($canonical);

        /** @var ?Marca $existing */
        $existing = $brands->first(function (Marca $brand) use ($targetKey) {
            return $this->compactKey($brand->nombre) === $targetKey;
        });

        if ($existing) {
            return $existing;
        }

        // Also check high-confidence fuzzy match against existing brands so typos never duplicate
        $fuzzy = $this->findBestFuzzyBrand($canonical, $brands);
        if ($fuzzy !== null) {
            return $fuzzy;
        }

        $marca = Marca::withoutGlobalScopes()->create([
            'empresa_id' => $empresaId,
            'sucursal_id' => $sucursalId,
            'nombre' => $canonical,
            'slug' => Str::slug($canonical),
            'estado' => true,
        ]);

        return $marca;
    }

    /**
     * Find or create a model for a given brand safely without duplicates.
     */
    public function findOrCreateModel(
        Marca $marca,
        string $modelName,
        int $empresaId,
        ?int $sucursalId = null,
        ?Collection $existingModels = null,
    ): Modelo {
        $formatted = $this->formatModelDisplayName($modelName);
        $models = $existingModels ?? Modelo::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->where('marca_id', $marca->id)
            ->get();

        $match = $this->matchModelInCollection($formatted, $models);
        if ($match['modelo'] !== null) {
            return $match['modelo'];
        }

        $familia = Familia::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->where('marca_id', $marca->id)
            ->first();

        if (! $familia) {
            $familia = Familia::withoutGlobalScopes()->create([
                'empresa_id' => $empresaId,
                'sucursal_id' => $sucursalId,
                'marca_id' => $marca->id,
                'nombre' => 'General',
                'estado' => true,
            ]);
        }

        $categoria = Categoria::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->where(function ($q) {
                $q->whereRaw('LOWER(nombre) LIKE ?', ['%smartphone%'])
                    ->orWhereRaw('LOWER(nombre) LIKE ?', ['%celular%'])
                    ->orWhereRaw('LOWER(nombre) LIKE ?', ['%tel%']);
            })
            ->first()
            ?? Categoria::withoutGlobalScopes()->where('empresa_id', $empresaId)->first();

        if (! $categoria) {
            $categoria = Categoria::withoutGlobalScopes()->create([
                'empresa_id' => $empresaId,
                'sucursal_id' => $sucursalId,
                'nombre' => 'General',
                'slug' => 'general',
                'estado' => true,
            ]);
        }

        return Modelo::withoutGlobalScopes()->create([
            'empresa_id' => $empresaId,
            'sucursal_id' => $sucursalId,
            'marca_id' => $marca->id,
            'familia_id' => $familia->id,
            'categoria_id' => $categoria->id,
            'nombre_comercial' => $formatted,
            'estado' => true,
        ]);
    }

    /**
     * Find similar brands in DB for duplicate warnings / UI suggestions.
     *
     * @return list<array{id: int, nombre: string, score: int}>
     */
    public function findSimilarBrands(string $query, Collection $marcas, int $limit = 5): array
    {
        $queryKey = $this->compactKey($query);
        if ($queryKey === '') {
            return [];
        }

        $canonicalKey = $this->compactKey($this->canonicalizeBrandName($query));
        $scored = [];

        foreach ($marcas as $marca) {
            $brandKey = $this->compactKey($marca->nombre);
            if ($brandKey === '') {
                continue;
            }

            $score = max(
                $this->similarityScore($queryKey, $brandKey),
                $canonicalKey !== $queryKey ? $this->similarityScore($canonicalKey, $brandKey) : 0
            );

            if ($score >= 60) {
                $scored[] = [
                    'id' => (int) $marca->id,
                    'nombre' => (string) $marca->nombre,
                    'score' => $score,
                ];
            }
        }

        usort($scored, fn (array $a, array $b) => $b['score'] <=> $a['score']);

        return array_slice($scored, 0, $limit);
    }

    /**
     * Find similar models in DB for duplicate warnings / UI suggestions.
     *
     * @return list<array{id: int, nombre: string, marca_id: int, score: int}>
     */
    public function findSimilarModels(string $query, Collection $modelos, int $limit = 5): array
    {
        $queryKey = $this->compactKey($query);
        if ($queryKey === '') {
            return [];
        }

        $scored = [];
        foreach ($modelos as $modelo) {
            $modelKey = $this->compactKey($modelo->nombre_comercial);
            if ($modelKey === '') {
                continue;
            }

            $score = $this->similarityScore($queryKey, $modelKey);
            if ($score >= 60) {
                $scored[] = [
                    'id' => (int) $modelo->id,
                    'nombre' => (string) $modelo->nombre_comercial,
                    'marca_id' => (int) $modelo->marca_id,
                    'score' => $score,
                ];
            }
        }

        usort($scored, fn (array $a, array $b) => $b['score'] <=> $a['score']);

        return array_slice($scored, 0, $limit);
    }

    /**
     * Detect brand from cleaned input and split out the remaining model text.
     *
     * @return array{
     *     marca: ?Marca,
     *     match_type: string,
     *     canonical_brand_name: ?string,
     *     brand_candidate: ?string,
     *     model_text: string
     * }
     */
    private function detectBrandAndModelText(string $cleaned, Collection $marcas): array
    {
        $tokens = preg_split('/\s+/u', trim($cleaned)) ?: [];
        $firstToken = $tokens[0] ?? '';
        $firstTwoTokens = count($tokens) >= 2 ? ($tokens[0] . ' ' . $tokens[1]) : '';
        $firstKey = $this->compactKey($firstToken);
        $firstTwoKey = $this->compactKey($firstTwoTokens);

        // 1. Direct exact match against existing DB brands (2 words first, then 1 word)
        foreach ([$firstTwoTokens, $firstToken] as $idx => $candidate) {
            $candidateKey = $this->compactKey($candidate);
            if ($candidateKey === '') {
                continue;
            }

            /** @var ?Marca $exact */
            $exact = $marcas->first(fn (Marca $m) => $this->compactKey($m->nombre) === $candidateKey);
            if ($exact) {
                $remaining = trim(implode(' ', array_slice($tokens, $idx === 0 ? 2 : 1)));

                return [
                    'marca' => $exact,
                    'match_type' => 'exact',
                    'canonical_brand_name' => $exact->nombre,
                    'brand_candidate' => $candidate,
                    'model_text' => $remaining,
                ];
            }
        }

        // 2. Check product-line prefixes (e.g. "iPhone 13 Pro", "Galaxy S23", "Redmi Note 12", "Moto G54")
        if ($firstKey !== '' && isset(self::PRODUCT_LINE_BRANDS[$firstKey])) {
            $lineInfo = self::PRODUCT_LINE_BRANDS[$firstKey];
            $canonicalBrand = $lineInfo['brand'];
            $rebuiltTokens = $tokens;
            $rebuiltTokens[0] = $lineInfo['canonical_prefix'];
            $modelText = trim(implode(' ', $rebuiltTokens));

            $existing = $this->findBrandByCanonicalOrFuzzy($canonicalBrand, $marcas);

            return [
                'marca' => $existing,
                'match_type' => $existing ? 'alias' : 'unmatched',
                'canonical_brand_name' => $canonicalBrand,
                'brand_candidate' => $firstToken,
                'model_text' => $modelText,
            ];
        }

        // 3. Check brand alias / typo dictionary on first 2 tokens or first token
        foreach ([$firstTwoKey => 2, $firstKey => 1] as $key => $tokenCount) {
            if ($key === '') {
                continue;
            }

            $canonicalBrand = $this->lookupBrandAlias($key);
            if ($canonicalBrand !== null) {
                $remainingTokens = array_slice($tokens, $tokenCount);
                // If customer wrote "Apple iPhone 13", keep "iPhone 13" as model; if "Samsung Galaxi S23", normalize "Galaxy S23"
                if (! empty($remainingTokens)) {
                    $nextKey = $this->compactKey($remainingTokens[0]);
                    if (isset(self::PRODUCT_LINE_BRANDS[$nextKey])) {
                        $remainingTokens[0] = self::PRODUCT_LINE_BRANDS[$nextKey]['canonical_prefix'];
                    }
                }
                $modelText = trim(implode(' ', $remainingTokens));
                $existing = $this->findBrandByCanonicalOrFuzzy($canonicalBrand, $marcas);

                return [
                    'marca' => $existing,
                    'match_type' => $existing ? 'alias' : 'unmatched',
                    'canonical_brand_name' => $canonicalBrand,
                    'brand_candidate' => implode(' ', array_slice($tokens, 0, $tokenCount)),
                    'model_text' => $modelText,
                ];
            }
        }

        // 4. Fuzzy match first token against existing DB brands (e.g. custom/regional brand in tenant DB)
        if ($firstToken !== '' && mb_strlen($firstKey) >= 3) {
            $fuzzyBrand = $this->findBestFuzzyBrand($firstToken, $marcas);
            if ($fuzzyBrand !== null) {
                return [
                    'marca' => $fuzzyBrand,
                    'match_type' => 'fuzzy',
                    'canonical_brand_name' => $fuzzyBrand->nombre,
                    'brand_candidate' => $firstToken,
                    'model_text' => trim(implode(' ', array_slice($tokens, 1))),
                ];
            }
        }

        // 5. Fallback: check if any known brand or product line appears anywhere in the string
        foreach ($tokens as $index => $token) {
            $key = $this->compactKey($token);
            if ($key === '') {
                continue;
            }

            if (isset(self::PRODUCT_LINE_BRANDS[$key])) {
                $lineInfo = self::PRODUCT_LINE_BRANDS[$key];
                $rebuilt = $tokens;
                $rebuilt[$index] = $lineInfo['canonical_prefix'];
                $existing = $this->findBrandByCanonicalOrFuzzy($lineInfo['brand'], $marcas);

                return [
                    'marca' => $existing,
                    'match_type' => $existing ? 'alias' : 'unmatched',
                    'canonical_brand_name' => $lineInfo['brand'],
                    'brand_candidate' => $token,
                    'model_text' => trim(implode(' ', array_slice($rebuilt, $index))),
                ];
            }

            $canonicalBrand = $this->lookupBrandAlias($key);
            if ($canonicalBrand !== null) {
                $existing = $this->findBrandByCanonicalOrFuzzy($canonicalBrand, $marcas);
                $remaining = array_values(array_filter(
                    $tokens,
                    fn ($t, $i) => $i !== $index,
                    ARRAY_FILTER_USE_BOTH
                ));

                return [
                    'marca' => $existing,
                    'match_type' => $existing ? 'alias' : 'unmatched',
                    'canonical_brand_name' => $canonicalBrand,
                    'brand_candidate' => $token,
                    'model_text' => trim(implode(' ', $remaining)),
                ];
            }
        }

        // 6. Unknown brand: only treat first token as brand if there are at least 2 tokens
        //    and the first token looks like a word (not purely numeric).
        if (count($tokens) >= 2 && preg_match('/^[a-zA-ZáéíóúÁÉÍÓÚñÑ]{2,}$/u', $firstToken)) {
            $cleanBrand = $this->canonicalizeBrandName($firstToken);

            return [
                'marca' => null,
                'match_type' => 'unmatched',
                'canonical_brand_name' => $cleanBrand,
                'brand_candidate' => $firstToken,
                'model_text' => trim(implode(' ', array_slice($tokens, 1))),
            ];
        }

        return [
            'marca' => null,
            'match_type' => 'unmatched',
            'canonical_brand_name' => null,
            'brand_candidate' => null,
            'model_text' => $cleaned,
        ];
    }

    /**
     * Match a formatted model string against a brand's existing models in DB.
     *
     * @return array{modelo: ?Modelo, match_type: string}
     */
    private function matchModelInCollection(string $formattedModel, Collection $modelos): array
    {
        $targetKey = $this->compactKey($formattedModel);
        if ($targetKey === '') {
            return ['modelo' => null, 'match_type' => 'unmatched'];
        }

        // 1. Exact compact-key match on nombre_comercial or codigo_modelo
        /** @var ?Modelo $exact */
        $exact = $modelos->first(function (Modelo $modelo) use ($targetKey) {
            if ($this->compactKey($modelo->nombre_comercial) === $targetKey) {
                return true;
            }
            if (! empty($modelo->codigo_modelo) && $this->compactKey($modelo->codigo_modelo) === $targetKey) {
                return true;
            }

            return false;
        });

        if ($exact) {
            return ['modelo' => $exact, 'match_type' => 'exact'];
        }

        // 2. Match ignoring optional product-line prefix (e.g. "S23 Ultra" <-> "Galaxy S23 Ultra")
        $strippedTarget = $this->stripProductLinePrefix($formattedModel);
        if ($strippedTarget !== '' && $strippedTarget !== $targetKey) {
            $lineMatch = $modelos->first(function (Modelo $modelo) use ($strippedTarget, $targetKey) {
                $dbKey = $this->compactKey($modelo->nombre_comercial);
                $dbStripped = $this->stripProductLinePrefix($modelo->nombre_comercial);

                return $dbStripped === $strippedTarget || $dbStripped === $targetKey || $dbKey === $strippedTarget;
            });

            if ($lineMatch) {
                return ['modelo' => $lineMatch, 'match_type' => 'exact'];
            }
        } else {
            // Input has no prefix (e.g. "S23 Ultra"), check if DB has "Galaxy S23 Ultra"
            $lineMatch = $modelos->first(function (Modelo $modelo) use ($targetKey) {
                return $this->stripProductLinePrefix($modelo->nombre_comercial) === $targetKey;
            });

            if ($lineMatch) {
                return ['modelo' => $lineMatch, 'match_type' => 'exact'];
            }
        }

        // 3. Safe fuzzy match: numeric tokens MUST match identically (so iPhone 13 never matches iPhone 14)
        $targetNumbers = $this->extractNumbers($formattedModel);
        $bestModelo = null;
        $bestScore = 0;

        foreach ($modelos as $modelo) {
            if ($this->extractNumbers($modelo->nombre_comercial) !== $targetNumbers) {
                continue;
            }

            $dbKey = $this->compactKey($modelo->nombre_comercial);
            $score = $this->similarityScore($targetKey, $dbKey);

            // Also compare stripped keys
            $dbStripped = $this->stripProductLinePrefix($modelo->nombre_comercial);
            if ($dbStripped !== '' && $strippedTarget !== '') {
                $score = max($score, $this->similarityScore($strippedTarget, $dbStripped));
            }

            if ($score >= 84 && $score > $bestScore) {
                $bestScore = $score;
                $bestModelo = $modelo;
            }
        }

        if ($bestModelo !== null) {
            return ['modelo' => $bestModelo, 'match_type' => 'fuzzy'];
        }

        return ['modelo' => null, 'match_type' => 'unmatched'];
    }

    private function findBrandByCanonicalOrFuzzy(string $canonicalBrand, Collection $marcas): ?Marca
    {
        $key = $this->compactKey($canonicalBrand);
        /** @var ?Marca $exact */
        $exact = $marcas->first(fn (Marca $m) => $this->compactKey($m->nombre) === $key);
        if ($exact) {
            return $exact;
        }

        return $this->findBestFuzzyBrand($canonicalBrand, $marcas);
    }

    private function findBestFuzzyBrand(string $candidate, Collection $marcas): ?Marca
    {
        $candidateKey = $this->compactKey($candidate);
        if (mb_strlen($candidateKey) < 3) {
            return null;
        }

        $best = null;
        $bestScore = 0;

        foreach ($marcas as $marca) {
            $brandKey = $this->compactKey($marca->nombre);
            if (mb_strlen($brandKey) < 3) {
                continue;
            }

            $distance = levenshtein($candidateKey, $brandKey);
            $maxLen = max(strlen($candidateKey), strlen($brandKey));
            $score = $this->similarityScore($candidateKey, $brandKey);

            $allowedDistance = $maxLen >= 6 ? 2 : 1;
            if ($distance <= $allowedDistance && $score >= 78 && $score > $bestScore) {
                $bestScore = $score;
                $best = $marca;
            }
        }

        return $best;
    }

    private function lookupBrandAlias(string $compactKey): ?string
    {
        foreach (self::BRAND_ALIASES as $canonical => $aliases) {
            foreach ($aliases as $alias) {
                if ($this->compactKey($alias) === $compactKey) {
                    return $canonical;
                }
            }
        }

        // Also fuzzy-check against canonical brand names (e.g. "samsng" -> "Samsung")
        if (strlen($compactKey) >= 4) {
            foreach (array_keys(self::BRAND_ALIASES) as $canonical) {
                $canonKey = $this->compactKey($canonical);
                if (strlen($canonKey) < 4) {
                    continue;
                }
                $distance = levenshtein($compactKey, $canonKey);
                $maxLen = max(strlen($compactKey), strlen($canonKey));
                if ($distance <= ($maxLen >= 6 ? 2 : 1) && $this->similarityScore($compactKey, $canonKey) >= 80) {
                    return $canonical;
                }
            }
        }

        return null;
    }

    public function canonicalizeBrandName(string $name): string
    {
        $clean = trim(preg_replace('/\s+/u', ' ', preg_replace('/[^\p{L}\p{N}\s+.-]/u', ' ', $name) ?? '') ?? '');
        if ($clean === '') {
            return '';
        }

        $aliasMatch = $this->lookupBrandAlias($this->compactKey($clean));
        if ($aliasMatch !== null) {
            return $aliasMatch;
        }

        // Preserve short all-caps acronyms like LG, HP, ZTE, TCL
        if (mb_strlen($clean) <= 3 && ctype_alpha(Str::ascii($clean))) {
            return mb_strtoupper($clean);
        }

        return mb_convert_case(mb_strtolower($clean), MB_CASE_TITLE, 'UTF-8');
    }

    public function formatModelDisplayName(string $modelText): string
    {
        $clean = trim(preg_replace('/\s+/u', ' ', preg_replace('/[^\p{L}\p{N}\s+.\/-]/u', ' ', $modelText) ?? '') ?? '');
        if ($clean === '') {
            return '';
        }

        $tokens = preg_split('/\s+/u', $clean) ?: [];
        $formatted = [];

        foreach ($tokens as $token) {
            $lower = mb_strtolower(Str::ascii($token));
            if (isset(self::MODEL_TOKEN_CASING[$lower])) {
                $formatted[] = self::MODEL_TOKEN_CASING[$lower];
                continue;
            }

            // Alphanumeric model codes like a54, s23, g54, m31, k40 -> uppercase letters + digits (A54, S23)
            if (preg_match('/^[a-z]{1,2}\d+[a-z]?$/i', $token)) {
                $formatted[] = strtoupper($token);
                continue;
            }

            // Pure numbers stay as-is
            if (ctype_digit($token)) {
                $formatted[] = $token;
                continue;
            }

            $formatted[] = mb_convert_case(mb_strtolower($token), MB_CASE_TITLE, 'UTF-8');
        }

        return implode(' ', $formatted);
    }

    public function stripConversationalNoise(string $raw): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $raw) ?? '');
        if ($text === '') {
            return '';
        }

        // Remove common emojis/symbols while keeping letters, numbers, spaces, +, -, ., /
        $text = trim(preg_replace('/[^\p{L}\p{N}\s+.\/-]/u', ' ', $text) ?? '');
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        // Strip leading conversational words iteratively (up to 4 passes)
        for ($i = 0; $i < 4; $i++) {
            $before = $text;
            foreach (self::LEADING_NOISE_PATTERNS as $pattern) {
                $candidate = trim((string) preg_replace($pattern, '', $text));
                if ($candidate !== '' && mb_strlen($candidate) >= 2) {
                    $text = $candidate;
                }
            }
            if ($text === $before) {
                break;
            }
        }

        return trim($text);
    }

    public function compactKey(string $value): string
    {
        $ascii = Str::ascii(mb_strtolower(trim($value)));

        return preg_replace('/[^a-z0-9]+/', '', $ascii) ?? '';
    }

    private function stripProductLinePrefix(string $modelName): string
    {
        $tokens = preg_split('/\s+/u', trim($modelName)) ?: [];
        if (count($tokens) >= 2) {
            $first = $this->compactKey($tokens[0]);
            if (isset(self::PRODUCT_LINE_BRANDS[$first])) {
                return $this->compactKey(implode(' ', array_slice($tokens, 1)));
            }
        }

        return $this->compactKey($modelName);
    }

    /**
     * @return list<string>
     */
    private function extractNumbers(string $value): array
    {
        preg_match_all('/\d+/', $value, $matches);

        return $matches[0] ?? [];
    }

    private function similarityScore(string $a, string $b): int
    {
        if ($a === '' || $b === '') {
            return 0;
        }
        if ($a === $b) {
            return 100;
        }

        similar_text($a, $b, $percent);
        $maxLen = max(strlen($a), strlen($b));
        $levPercent = $maxLen > 0 ? max(0, (1 - (levenshtein($a, $b) / $maxLen)) * 100) : 0;

        return (int) round(($percent + $levPercent) / 2);
    }
}
