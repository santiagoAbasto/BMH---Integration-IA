<?php

declare(strict_types=1);

namespace Tests\Feature\Bmh;

use App\Domain\Catalog\Contracts\CatalogRepositoryInterface;
use App\Domain\Search\DTO\SearchQuery;
use App\Domain\Search\VisionMatchService;
use App\Models\Ai\AiAttachment;
use App\Models\Ai\AiConversation;
use App\Models\Ai\AiCorrectionRule;
use App\Models\Ai\AiFeedback;
use App\Models\Ai\AiMessageRecord;
use App\Services\Ai\ApprovedCorrectionService;
use App\Services\Ai\DTO\ImageAnalysis;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Equivalencias aprendidas en demo.
 *
 * El catálogo trae el cross-reference de fabricante cargado en ~12% de los
 * productos. Cuando una persona confirma, en demo, cuál era la pieza de una
 * foto cuyo número grabado el catálogo no conocía, ese número queda ligado al
 * producto y la próxima foto que lo traiga ya lo ubica. Generaliza a cualquier
 * foto donde se lea el mismo número, no sólo a la misma imagen.
 */
final class EquivalenciasAprendidasTest extends TestCase
{
    private int $productId;

    private string $productCode;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            '2026_11_04_000001_add_correction_workflow_to_ai_feedback',
            '2026_11_05_000001_create_ai_correction_rules_table',
            '2026_11_16_000001_add_learning_to_ai_corrections_and_demo_accounts',
        ] as $migration) {
            $this->artisan('migrate', ['--path' => "database/migrations/{$migration}.php", '--force' => true])->assertSuccessful();
        }

        $this->limpiar();

        $product = app(CatalogRepositoryInterface::class)->findByCode('1833')[0];
        $this->productId = $product->id;
        $this->productCode = (string) $product->code;
    }

    protected function tearDown(): void
    {
        $this->limpiar();
        parent::tearDown();
    }

    private function limpiar(): void
    {
        foreach (['ai_correction_rules', 'ai_feedback', 'ai_attachments', 'ai_messages', 'ai_conversations'] as $table) {
            DB::connection('mysql_ai')->table($table)->delete();
        }
    }

    /** Arma una conversación con una foto cuyo análisis leyó estos códigos, y el feedback que la confirma. */
    private function feedbackConCodigos(array $visibleCodes, bool $wasCorrect = true): AiFeedback
    {
        $conversation = AiConversation::query()->create([
            'customer_id' => 1, 'mode' => 'customer', 'status' => 'active',
        ]);
        $userMessage = AiMessageRecord::query()->create([
            'conversation_id' => $conversation->id, 'role' => 'user', 'content' => 'mirá la foto',
        ]);
        AiAttachment::query()->create([
            'conversation_id' => $conversation->id, 'message_id' => $userMessage->id,
            'disk' => 'ai_private', 'path' => 'x.jpg', 'mime' => 'image/jpeg', 'bytes' => 10,
            'analysis' => ['visible_codes' => $visibleCodes],
        ]);
        $answer = AiMessageRecord::query()->create([
            'conversation_id' => $conversation->id, 'role' => 'assistant', 'content' => 'no lo encontré',
        ]);

        return AiFeedback::query()->create([
            'conversation_id' => $conversation->id, 'message_id' => $answer->id, 'customer_id' => 1,
            'product_id' => $wasCorrect ? $this->productId : null,
            'expected_product_id' => $wasCorrect ? null : $this->productId,
            'was_correct' => $wasCorrect, 'review_status' => $wasCorrect ? 'confirmed' : 'approved',
        ]);
    }

    public function test_confirmar_en_demo_liga_el_numero_al_producto_y_otra_foto_lo_encuentra(): void
    {
        // El número grabado que la foto mostraba y que el catálogo no conoce.
        $numero = 'ZZEQUIV777';
        $feedback = $this->feedbackConCodigos([$numero]);

        $aprendidas = app(ApprovedCorrectionService::class)->rememberCodeEquivalences($feedback, 'demo_account');
        $this->assertSame(1, $aprendidas);

        $rule = AiCorrectionRule::query()->where('fingerprint_kind', 'code')->sole();
        $this->assertSame($this->productId, (int) $rule->expected_product_id);
        $this->assertSame(hash('sha256', $numero), $rule->input_fingerprint);

        // Y una foto NUEVA que lee el mismo número encuentra el producto, aunque
        // ese número no exista como código en el catálogo.
        $analysis = new ImageAnalysis(
            partType: 'repuesto',
            confidence: 0.8,
            detectedText: [$numero],
            visibleCodes: [$numero],
            textConfidence: 0.9,
        );
        $resultado = app(VisionMatchService::class)->match($analysis, new SearchQuery());

        $this->assertSame('vision_code', $resultado['strategy']);
        $this->assertContains($this->productCode, array_map(
            static fn ($c): string => (string) $c->product->code,
            $resultado['candidates'],
        ));
    }

    public function test_no_aprende_un_numero_que_el_catalogo_ya_lleva_al_producto(): void
    {
        // El código propio del producto ya resuelve: no hay equivalencia nueva.
        $feedback = $this->feedbackConCodigos([$this->productCode]);

        $aprendidas = app(ApprovedCorrectionService::class)->rememberCodeEquivalences($feedback, 'demo_account');

        $this->assertSame(0, $aprendidas);
        $this->assertSame(0, AiCorrectionRule::query()->where('fingerprint_kind', 'code')->count());
    }
}
