<?php

namespace Tests\Unit;

use App\Services\DeviceCatalogMatcherService;
use Illuminate\Support\Collection;
use Tests\TestCase;

class DeviceCatalogMatcherServiceTest extends TestCase
{
    public function test_strips_conversational_noise_and_normalizes_display_names(): void
    {
        $service = new DeviceCatalogMatcherService();

        $this->assertSame('samsung s23 ultra', $service->stripConversationalNoise('Hola tengo un celular samsung s23 ultra'));
        $this->assertSame('Samsung', $service->canonicalizeBrandName('sansung'));
        $this->assertSame('Xiaomi', $service->canonicalizeBrandName('xaomi'));
        $this->assertSame('Apple', $service->canonicalizeBrandName('aple'));
        $this->assertSame('iPhone 13 Pro Max', $service->formatModelDisplayName('iphone 13 pro max'));
        $this->assertSame('Galaxy S23 Ultra 5G', $service->formatModelDisplayName('galaxy s23 ultra 5g'));
        $this->assertSame('A54 5G', $service->formatModelDisplayName('a54 5g'));
    }

    public function test_find_similar_brands_detects_typos_without_false_positives(): void
    {
        $service = new DeviceCatalogMatcherService();

        $marcas = new Collection([
            (object) ['id' => 1, 'nombre' => 'Samsung'],
            (object) ['id' => 2, 'nombre' => 'Apple'],
            (object) ['id' => 3, 'nombre' => 'Xiaomi'],
            (object) ['id' => 4, 'nombre' => 'Motorola'],
        ]);

        $similar = $service->findSimilarBrands('sansung', $marcas);
        $this->assertNotEmpty($similar);
        $this->assertSame('Samsung', $similar[0]['nombre']);
        $this->assertSame(100, $similar[0]['score']);

        $similarMoto = $service->findSimilarBrands('motorolla', $marcas);
        $this->assertNotEmpty($similarMoto);
        $this->assertSame('Motorola', $similarMoto[0]['nombre']);
    }

    public function test_find_similar_models_ranks_closest_model_first(): void
    {
        $service = new DeviceCatalogMatcherService();

        $modelos = new Collection([
            (object) ['id' => 10, 'marca_id' => 1, 'nombre_comercial' => 'Galaxy S23 Ultra'],
            (object) ['id' => 11, 'marca_id' => 1, 'nombre_comercial' => 'Galaxy A54'],
            (object) ['id' => 12, 'marca_id' => 1, 'nombre_comercial' => 'Galaxy S22'],
        ]);

        $similar = $service->findSimilarModels('Galaxi S23 Ulta', $modelos);
        $this->assertNotEmpty($similar);
        $this->assertSame('Galaxy S23 Ultra', $similar[0]['nombre']);
        $this->assertGreaterThanOrEqual(80, $similar[0]['score']);
    }
}
