<?php

declare(strict_types=1);

namespace App\Domain\Search;

use App\Domain\Catalog\CatalogFamilyResolver;
use App\Domain\Catalog\CatalogSemanticLayer;
use App\Domain\Catalog\Contracts\CatalogRepositoryInterface;
use App\Domain\Catalog\DTO\ProductView;
use App\Domain\Catalog\Legacy\ProductImageService;
use App\Domain\Search\DTO\Candidate;
use App\Domain\Search\DTO\SearchQuery;
use App\Services\Ai\ApprovedCorrectionService;
use App\Services\Ai\Contracts\AiProviderInterface;
use App\Services\Ai\DTO\ImageAnalysis;
use App\Services\Ai\Support\ImageAnalysisSchema;
use Illuminate\Support\Facades\Log;

/**
 * Convierte una foto en candidatos reales del catálogo.
 *
 * El embudo, en orden de autoridad decreciente:
 *
 *   1. CÓDIGO LEÍDO      → búsqueda exacta / normalizada / por equivalencia.
 *                          Es un match DURO: la base confirma o descarta.
 *   2. RUBRO + ATRIBUTOS → filtro estructurado sobre lo que la visión observó
 *                          (terminales, pines, dientes, voltaje impreso…).
 *   3. COMPARACIÓN VISUAL → recién con pocos candidatos, se le muestran al
 *                          modelo la foto del cliente y las fotos de catálogo
 *                          para que ordene por parecido.
 *
 * El paso 3 va último a propósito. Mandarle 5.054 imágenes a un modelo sería
 * caro, lento y peor: la similitud visual entre dos rotores es altísima y no
 * discrimina. Sirve para desempatar 4 candidatos, no para buscar entre miles.
 *
 * Y en ningún caso la foto decide sola: el resultado entra al ranking como una
 * señal más, con el peso más bajo de la tabla (`vision_similarity`), muy por
 * debajo de un código exacto.
 *
 * @see docs/ai-architecture.md §"Visión"
 */
final class VisionMatchService
{
    /**
     * Desde qué confianza de la visión se le cree a la foto por encima de un
     * código leído que apunta a otra familia de piezas.
     */
    private const CONFIANZA_PARA_DUDAR_DEL_CODIGO = 0.7;

    public function __construct(
        private readonly CatalogRepositoryInterface $catalog,
        private readonly HybridProductSearchService $search,
        private readonly CandidateRankingService $ranking,
        private readonly ProductImageService $images,
        private readonly CatalogFamilyResolver $familias,
        private readonly CatalogImageFingerprintIndex $catalogImageIndex,
        private readonly CatalogDescriptionEmbeddingIndex $descriptionIndex,
        private readonly ApprovedCorrectionService $corrections,
    ) {
    }

    /**
     * @return array{
     *     candidates: list<Candidate>,
     *     strategy: string,
     *     code_hits: list<string>,
     *     compared: bool,
     *     notes: list<string>
     * }
     */
    public function match(
        ImageAnalysis $analysis,
        SearchQuery $baseQuery,
        ?AiProviderInterface $provider = null,
        ?string $customerImagePath = null,
    ): array {
        $notes = [];
        $codigoDescartado = false;
        $notaDelCodigo = null;

        /*
         * Antes de pedirle atributos a la foto, buscamos si es (o es casi) una
         * imagen que ya pertenece al catálogo. Este camino no depende de que
         * la IA haya sabido nombrar el rubro: es el que cubre una captura o una
         * foto descargada de la propia web.
         */
        // Un código IMPRESO en una captura del catálogo que existe en la base
        // manda sobre un parecido visual: una página de celular (alta y casi
        // toda blanca) se parecía por casualidad a fotos sueltas, el índice
        // devolvía otro producto y se salteaba la lectura del código.
        $codigoImpreso = $analysis->isCatalogScreenshot()
            && $analysis->catalogCode !== null
            && $this->productosPorCodigoImpreso($analysis->catalogCode) !== [];

        if ($customerImagePath !== null && ! $codigoImpreso) {
            $indexed = $this->candidatesFromCatalogImageIndex($customerImagePath);

            /*
             * Una imagen que el modelo no pudo leer (ni código ni nombre) y que
             * sólo se PARECE DE LEJOS a una del catálogo no alcanza para afirmar
             * nada. Es el caso de una foto del monitor: la huella queda floja y
             * la comparación visual confunde piezas que se ven casi iguales
             * (fichas, conectores), devolviendo una equivocada con confianza.
             * Caso real: una foto de la ficha impo1734 daba "30054" u otro
             * conector. Sólo se confía en la huella si es CASI IDÉNTICA (una
             * captura de pantalla real, distancia ~0); si no, se descarta y más
             * abajo se pide una captura legible (código o nombre a la vista).
             */
            if ($indexed !== []
                && ! $analysis->imageUsable
                && ! $analysis->hasReliableCode()
                && ! $this->huellaCasiIdentica($indexed)) {
                $indexed = [];
            }

            if ($indexed !== []) {
                $compared = false;

                if ($provider !== null) {
                    $comparison = $this->compararImagenes($provider, $customerImagePath, $indexed);

                    if ($comparison !== null && $comparison['verified'] === false && ! $this->huellaCasiIdentica($indexed)) {
                        /*
                         * La comparación visual vio las dos fotos y dijo que
                         * ninguna coincide con claridad: el parecido de huella
                         * era casualidad. Caso real (2026-11-19): la foto de un
                         * estator dio "ALTERNADOR UNIVERSAL BOSCH" como único
                         * candidato y se salteó la búsqueda por rubro. Se
                         * descarta y se sigue con lo que la foto sí muestra.
                         */
                        $indexed = [];
                    } elseif ($comparison !== null) {
                        $indexed = $comparison['candidates'];
                        $compared = true;

                        if ($comparison['note'] !== null) {
                            $notes[] = $comparison['note'];
                        }
                    }
                }
            }

            if ($indexed !== []) {
                array_unshift($notes, 'La foto coincide visualmente con una imagen del catálogo. Confirmame la pieza antes de agregarla al carrito.');

                return [
                    'candidates' => $indexed,
                    'strategy' => $compared ? 'catalog_image_index+vision_compared' : 'catalog_image_index',
                    'code_hits' => [],
                    'compared' => $compared,
                    'notes' => $notes,
                ];
            }
        }

        // El código recordado de un turno anterior no puede pisar a la foto nueva.
        $notes = array_merge($notes, $this->soltarCodigoDeUnTurnoAnterior($baseQuery, $analysis));

        if (! $analysis->imageUsable && ! $analysis->hasReliableCode()) {
            return [
                'candidates' => [],
                'strategy' => 'unusable_image',
                'code_hits' => [],
                'compared' => false,
                'notes' => [$analysis->unusableReason ?? 'La foto no permite identificar la pieza.'],
            ];
        }

        if (! $analysis->imageUsable && $analysis->unusableReason !== null) {
            $notes[] = $analysis->unusableReason.' Sólo usaré el texto que sí pudo leerse.';
        }

        /*
         * El rubro se resuelve primero, aunque el código venga después en el
         * orden de autoridad: sirve para completar el código y para descartar
         * aciertos de otra familia.
         */
        $rubros = $baseQuery->categoryIds !== [] ? $baseQuery->categoryIds : $this->resolverRubros($analysis);

        // --- 1. Códigos leídos: la señal más fuerte -----------------------
        [$porCodigo, $codigosQueExisten, $codigoEfectivo] = $this->buscarPorCodigosLeidos($analysis, $rubros);

        $porCodigo = $this->familias->preferirDelRubro($porCodigo, $rubros);

        /*
         * Un código leído por OCR es una interpretación, no un hecho.
         *
         * El hecho es que ese código existe en el catálogo; que sea EL de esta
         * pieza es otra cosa. Un dígito mal leído no devuelve "nada", devuelve
         * OTRO artículo, y con confianza máxima: una foto de un regulador de 5
         * pines se leyó como "1175" —dice 17705— y el catálogo contestó, muy
         * seguro de sí, con un inducido de arranque para Dodge.
         *
         * Cuando la foto muestra claramente qué tipo de pieza es y el código
         * apunta a otra familia, la equivocada es la lectura. Se descarta y se
         * sigue con lo que la foto sí muestra, que acá era mucho: regulador,
         * cinco pines.
         */
        if ($porCodigo !== [] && $this->elCodigoContradiceLaFoto($porCodigo, $rubros, $analysis)) {
            $notes[] = sprintf(
                'Leí algo parecido a %s, pero en el catálogo ese código es otra pieza, no %s. '
                .'Debo haber leído mal algún número, así que busco por lo que se ve en la foto.',
                $this->enumerar(array_slice($codigosQueExisten, 0, 2)),
                $analysis->partType !== null ? 'la que se ve acá' : 'la de la foto',
            );

            $porCodigo = [];
            $codigosQueExisten = [];
            $codigoDescartado = true;
            $notaDelCodigo = array_key_last($notes);
        }

        if ($porCodigo !== []) {
            $query = clone $baseQuery;
            $query->code = $codigoEfectivo ?? $codigosQueExisten[0] ?? null;
            $query->fromVision = true;
            $query->codeConfidence = $analysis->textConfidence;

            $notes[] = sprintf(
                'Leí %s en '.($analysis->isCatalogScreenshot() ? 'la captura' : 'la pieza').' y %s en el catálogo.',
                $this->enumerar($codigosQueExisten),
                count($codigosQueExisten) === 1 ? 'está' : 'están',
            );

            return [
                'candidates' => $this->ranking->rank($porCodigo, $query),
                'strategy' => 'vision_code',
                'code_hits' => $codigosQueExisten,
                'compared' => false,
                'notes' => $notes,
            ];
        }

        // Si el código ya se descartó por contradecir la foto, no hay que
        // volver a hablar de él: ya se explicó, y decir además que "no figura"
        // sería confuso —figuraba, pero era otra pieza—.
        if ($analysis->hasCode() && ! $codigoDescartado) {
            $notes[] = sprintf(
                'Leí %s en '.($analysis->isCatalogScreenshot() ? 'la captura' : 'la pieza').', pero no figura en el catálogo de BMH.',
                $this->enumerar(array_slice($analysis->searchCodes(), 0, 3)),
            );
        }

        // --- 1.b El título impreso en la imagen ---------------------------
        $porTitulo = $this->buscarPorTitulo($analysis);

        if ($porTitulo !== []) {
            $notes[] = 'El título que se lee en la imagen coincide con el catálogo. Confirmame la pieza antes de agregarla al carrito.';
            $compared = false;

            if ($provider !== null && $customerImagePath !== null) {
                $comparados = $this->compararImagenes($provider, $customerImagePath, $porTitulo);

                if ($comparados !== null) {
                    $porTitulo = $comparados['candidates'];
                    $compared = true;

                    if ($comparados['note'] !== null) {
                        $notes[] = $comparados['note'];
                    }
                }
            }

            return [
                'candidates' => $porTitulo,
                'strategy' => $compared ? 'vision_title+vision_compared' : 'vision_title',
                'code_hits' => [],
                'compared' => $compared,
                'notes' => $notes,
            ];
        }

        /*
         * --- Rodamientos: sin código exacto, no se adivina ----------------
         *
         * Un rodamiento es un anillo de acero: el 6906, el 6003 y el 6001 son
         * visualmente idénticos y sólo el número grabado los distingue. Sin un
         * código que exista en el catálogo, comparar fotos sólo ofrece un
         * "parecido" que confunde. Caso real: una foto de monitor con dos
         * rodamientos se leyó "6001LU" (la pieza era 6906NTN) y el sistema
         * devolvía 6003NTN como idéntico. Antes que arriesgar la pieza
         * equivocada, pedimos el código legible.
         *
         * ponytail: también apaga la sugerencia de "número parecido" para este
         * rubro, a propósito: el número leído puede estar muy errado (6906→6001)
         * y un "¿no será X?" basado en eso engaña igual. Si hiciera falta
         * afinarlo, reactivar sólo cuando textConfidence sea alta.
         */
        if ($this->esRodamiento($analysis)) {
            $notes[] = 'Es un rodamiento. Los rodamientos se ven todos iguales en una foto y sólo el número grabado los distingue, '
                .'así que no conviene arriesgar uno por parecido. Pedile al cliente una foto nítida de UN solo rodamiento donde se '
                .'lea el código completo, o una captura del producto en la web. No ofrezcas un rodamiento "parecido".';

            return [
                'candidates' => [],
                'strategy' => 'rodamiento_needs_code',
                'code_hits' => [],
                'compared' => false,
                'notes' => $notes,
            ];
        }

        // --- 2. Rubro + atributos observados ------------------------------
        $query = $this->construirQuery($analysis, $baseQuery, $rubros);

        if ($query->isEmpty()) {
            return [
                'candidates' => [],
                'strategy' => 'vision_insufficient',
                'code_hits' => [],
                'compared' => false,
                'notes' => array_merge($notes, [
                    'Con esta foto no puedo determinar el rubro. Un código grabado o el tipo de pieza me alcanzaría.',
                ]),
            ];
        }

        $candidates = $this->search->search($query, true);

        /*
         * --- 2.b El número más parecido dentro del rubro -------------------
         *
         * El OCR sobre dígitos estampados en bajorrelieve se come caracteres:
         * en una pieza que dice 17705 leyó "1775". Dentro del rubro correcto la
         * diferencia de un carácter no es ambigua, y preguntarlo es lo que haría
         * cualquiera en el mostrador —"¿no será 17705?"— en vez de dar la
         * consulta por perdida.
         *
         * Se ofrece como sugerencia, no como certeza: sube al principio de la
         * lista pero no llega a la confianza de un código bien leído.
         */
        $sugeridos = $this->sugerirPorCodigoParecido($analysis, $rubros, $candidates);

        if ($sugeridos !== []) {
            $candidates = $sugeridos['candidates'];

            /*
             * Si ya se había avisado que el código no cerraba, esta nota lo
             * reemplaza: son la misma noticia y decirla dos veces, con dos
             * explicaciones distintas del mismo número, sólo confunde.
             */
            if ($notaDelCodigo !== null) {
                $notes[$notaDelCodigo] = $sugeridos['note'];
            } else {
                $notes[] = $sugeridos['note'];
            }
        }

        /*
         * Sin rubro reconocido y sin atributos, lo único que queda es el
         * `part_type` como texto libre. A veces alcanza —"bendix" aparece en
         * nombres de producto aunque no sea un rubro— pero si tampoco devuelve
         * nada, la foto sencillamente no dio información buscable y hay que
         * decirlo en vez de fingir una búsqueda.
         */
        if ($candidates === [] && $query->categoryIds === [] && $query->attributes === []) {
            return [
                'candidates' => [],
                'strategy' => 'vision_insufficient',
                'code_hits' => [],
                'compared' => false,
                'notes' => array_merge($notes, [
                    'Veo la pieza pero no logro ubicarla en el catálogo. Si tiene algún número grabado o me decís de qué equipo salió, la encuentro.',
                ]),
            ];
        }

        // Fotos reales que el equipo enseñó para productos de este rubro: entran
        // como candidatos y se comparan con la foto nueva (ver ejemplosEnsenados).
        $ejemplos = $this->ejemplosEnsenados($query->categoryIds);

        if ($ejemplos['candidates'] !== []) {
            // Después de los 3 primeros: entran en la comparación (que mira los
            // primeros 12) pero sólo suben si la foto nueva los confirma.
            $resto = array_values(array_filter(
                $candidates,
                static fn (Candidate $c): bool => ! isset($ejemplos['paths'][$c->product->id]),
            ));
            $candidates = array_merge(array_slice($resto, 0, 3), $ejemplos['candidates'], array_slice($resto, 3));
        }

        /*
         * Búsqueda por DESCRIPCIÓN (embeddings): productos cuya foto se describe
         * parecido a la del cliente, aunque el rubro se haya resuelto mal. Caso
         * real: una ficha de 2 pines (IMPO1426) caía en "reguladores" y no
         * aparecía; por descripción entra igual. Van adelante para que la
         * comparación visual los mire y el cliente confirme.
         * ponytail: no cubre el caso de query sin rubro ni atributos (vuelve
         * "insuficiente" antes); agregar ahí si aparece.
         */
        $porDescripcion = $this->candidatesFromDescriptionEmbeddings($analysis);

        if ($porDescripcion !== []) {
            $yaEstan = array_fill_keys(
                array_map(static fn (Candidate $c): int => $c->product->id, $candidates),
                true,
            );
            $nuevos = array_values(array_filter(
                $porDescripcion,
                static fn (Candidate $c): bool => ! isset($yaEstan[$c->product->id]),
            ));
            $candidates = array_merge($nuevos, $candidates);
        }

        /*
         * --- 3. Comparación visual de los MEJORES candidatos ---------------
         *
         * No es un filtro, es un desempate. Corre siempre que haya foto y
         * candidatos, pero sólo contra los primeros del ranking: comparar 24
         * imágenes costaría 6 veces más y no serviría más, porque los que están
         * abajo ya perdieron por señales más duras que el parecido visual.
         *
         * El costo queda acotado por configuración, sin importar si el rubro
         * tenía 5 candidatos o 400.
         */
        $compared = false;

        if ($provider !== null && $customerImagePath !== null && $candidates !== []) {
            $comparados = $this->compararImagenes($provider, $customerImagePath, $candidates, $ejemplos['paths']);

            if ($comparados !== null) {
                $candidates = $comparados['candidates'];
                $compared = true;

                if ($comparados['note'] !== null) {
                    $notes[] = $comparados['note'];
                }
            }
        }

        if (! $compared && count($candidates) > $this->maxComparisonImages()) {
            $notes[] = sprintf(
                'Hay %d piezas parecidas. Con un dato más te digo cuál es.',
                count($candidates),
            );
        }

        return [
            'candidates' => $candidates,
            'strategy' => $compared ? 'vision_compared' : 'vision_attributes',
            'code_hits' => [],
            'compared' => $compared,
            'notes' => $notes,
        ];
    }

    /**
     * El código impreso en una captura, tal cual o con las confusiones típicas
     * de OCR. Sólo productos públicos.
     *
     * @return list<ProductView>
     */
    private function productosPorCodigoImpreso(string $codigo): array
    {
        $productos = $this->catalog->findByCode($codigo);

        if ($productos === []) {
            $productos = $this->catalog->findByNormalizedCode($codigo);
        }

        if ($productos === []) {
            $productos = $this->productosPorCodigoConfundible($codigo);
        }

        return array_values(array_filter(
            $productos,
            static fn (ProductView $p): bool => $p->condition->isPublic(),
        ));
    }

    /**
     * Prueba el código cambiando I/L por 1 y O por 0 (y al revés), de a uno y
     * de a dos, o sacando un carácter ambiguo de más. Sólo se usa cuando el código exacto no existe: un cambio que
     * da con un producto real es casi seguro la lectura correcta.
     *
     * @return list<ProductView>
     */
    private function productosPorCodigoConfundible(string $codigo): array
    {
        $codigo = mb_strtoupper(trim($codigo));
        $pares = ['I' => '1', 'L' => '1', '1' => 'I', 'O' => '0', '0' => 'O'];
        $posiciones = [];

        for ($i = 0, $n = strlen($codigo); $i < $n; $i++) {
            if (isset($pares[$codigo[$i]])) {
                $posiciones[] = $i;
            }
        }

        // Más de 8 caracteres ambiguos es demasiado ruido para adivinar.
        if ($posiciones === [] || count($posiciones) > 8) {
            return [];
        }

        $variantes = [];

        foreach ($posiciones as $a) {
            $variantes[] = substr_replace($codigo, $pares[$codigo[$a]], $a, 1);
        }

        foreach ($posiciones as $indice => $a) {
            foreach (array_slice($posiciones, $indice + 1) as $b) {
                $v = substr_replace($codigo, $pares[$codigo[$a]], $a, 1);
                $variantes[] = substr_replace($v, $pares[$codigo[$b]], $b, 1);
            }
        }

        // El OCR también agrega un trazo vertical de más ("POLI16066" por
        // POL16066): se prueba sacando, de a uno, cada carácter ambiguo.
        foreach ($posiciones as $a) {
            $variantes[] = substr_replace($codigo, '', $a, 1);
        }

        foreach (array_unique($variantes) as $variante) {
            if (strlen($variante) < 3) {
                continue;
            }

            $productos = $this->catalog->findByCode($variante);

            if ($productos !== []) {
                return $productos;
            }
        }

        return [];
    }

    /**
     * Busca por el nombre del producto cuando se lee impreso en la imagen.
     *
     * Caso real: una foto hecha a la pantalla, con el visor ampliado de la foto
     * del producto, donde sólo se lee «PASSAT, AMAROK POLEA CRICKET BOSCH». No
     * hay código, pero el nombre da con un único producto. Un número del texto
     * (cotas, voltajes, precios) endurece la búsqueda sin identificar nada: se
     * ignora. Sólo cuenta si el título deja 3 productos o menos; uno genérico
     * («ALTERNADOR BOSCH») trae medio catálogo y no identifica.
     *
     * @return list<Candidate>
     */
    private function buscarPorTitulo(ImageAnalysis $analysis): array
    {
        if ($analysis->productText === null) {
            return [];
        }

        $palabras = array_values(array_filter(
            preg_split('/[\s,;:]+/u', $analysis->productText) ?: [],
            static fn (string $w): bool => mb_strlen($w) >= 3 && preg_match('/\d/u', $w) !== 1,
        ));

        if (count($palabras) < 2) {
            return [];
        }

        $candidates = $this->search->search(
            new SearchQuery(rawText: implode(' ', $palabras), fromVision: true, limit: 4),
            true,
        );

        if ($candidates === [] || count($candidates) > 3) {
            return [];
        }

        foreach ($candidates as $candidate) {
            $candidate->addSignal('catalog_title', (float) config('bmh.ranking.weights.catalog_title', 55.0));
            $candidate->matchedOn[] = 'el título impreso en la imagen';
        }

        return $candidates;
    }

    /**
     * El `code` de la consulta base sale de la MEMORIA de la conversación: lo
     * escribió el cliente en un turno anterior, no lo leyó esta foto.
     *
     * Caso real: el cliente escribió "2232" (un rotor) y en el turno siguiente
     * subió la foto de una ficha. El código viejo se buscaba como coincidencia
     * exacta y el asesor contestó "ROTOR BOSCH 2232", confianza muy alta, a la
     * foto de un conector.
     *
     * Se descarta sólo si la foto es clara, contradice al producto de ese código
     * (misma regla que para un código leído) y el cliente no lo repitió en este
     * mensaje. Modifica la consulta recibida a propósito: el orquestador la usa
     * después para redactar y no debe seguir hablando del código viejo.
     *
     * @return list<string> notas para el cliente
     */
    private function soltarCodigoDeUnTurnoAnterior(SearchQuery $query, ImageAnalysis $analysis): array
    {
        if ($query->code === null || ! $analysis->imageUsable) {
            return [];
        }

        $codigo = CatalogSemanticLayer::normalizeCode($query->code);

        // Si lo escribió en este mismo mensaje, lo dice él ahora: se respeta.
        if ($codigo !== '' && str_contains(CatalogSemanticLayer::normalizeCode((string) $query->rawText), $codigo)) {
            return [];
        }

        $productos = $this->catalog->findByCode($query->code);

        if ($productos === []) {
            $productos = $this->catalog->findByNormalizedCode($query->code);
        }

        $productos = array_values(array_filter(
            $productos,
            static fn (ProductView $p): bool => $p->condition->isPublic(),
        ));

        $rubros = $query->categoryIds !== [] ? $query->categoryIds : $this->resolverRubros($analysis);

        if ($productos === [] || ! $this->elCodigoContradiceLaFoto($productos, $rubros, $analysis)) {
            return [];
        }

        $descartado = $query->code;
        $query->code = null;
        $query->codeConfidence = null;

        return [sprintf(
            'Antes me pasaste el código %s, pero esta foto parece otra pieza, así que busco por lo que se ve en la foto.',
            $descartado,
        )];
    }

    /**
     * Prueba cada código leído contra el catálogo: exacto, normalizado,
     * equivalencia y —último recurso— parcial.
     *
     * @return array{0: list<ProductView>, 1: list<string>, 2: string|null}
     */
    private function buscarPorCodigosLeidos(ImageAnalysis $analysis, array $rubros = []): array
    {
        if (! $analysis->hasReliableCode()) {
            return [[], [], null];
        }

        /** @var array<int, ProductView> $encontrados */
        $encontrados = [];
        $aciertos = [];

        // El código que hay que usar para rankear, que no siempre es el que se
        // leyó: en la pieza dice "17705" y en el catálogo es "REG17705".
        $efectivo = null;

        foreach ($analysis->searchCodes() as $codigo) {
            $delCodigo = [];

            foreach ([
                'exacto' => fn (): array => $this->catalog->findByCode($codigo),
                'normalizado' => fn (): array => $this->catalog->findByNormalizedCode($codigo),
                // En la pieza suele venir grabado sólo el número; el catálogo lo
                // guarda con la familia adelante. "17705" leído en un regulador
                // es REG17705, y así deja de ser una coincidencia parcial que
                // arrastra la polea POL17705 del mismo número.
                'prefijo' => fn (): array => $this->familias->completarCodigo($codigo, $rubros),
                'equivalente' => fn (): array => $this->catalog->findByEquivalence($codigo, 10),
                // Equivalencia que una persona enseñó en demo: el número grabado
                // que el catálogo no conoce, ligado a su producto al confirmarlo.
                'aprendido' => fn (): array => $this->porEquivalenciaAprendida($codigo),
                // El OCR confunde I/L con 1 y O con 0: "POLI6066" es POL16066.
                'confundible' => fn (): array => $this->productosPorCodigoConfundible($codigo),
            ] as $nombre => $intento) {
                $delCodigo = $intento();

                if ($delCodigo !== []) {
                    // Reconstruir el código no es una coincidencia parcial: es
                    // el código exacto, escrito como lo escribe BMH. El ranking
                    // tiene que verlo así o el acierto queda en confianza baja.
                    if ($nombre === 'prefijo' || $nombre === 'confundible') {
                        $efectivo ??= $delCodigo[0]->code;
                    }

                    break;
                }
            }

            // El OCR se come caracteres: si el código completo no da, se prueba
            // como fragmento. "0120450025" mal leído sigue teniendo una raíz útil.
            if ($delCodigo === [] && mb_strlen(CatalogSemanticLayer::normalizeCode($codigo)) >= 5) {
                $delCodigo = $this->catalog->searchByPartialCode($codigo, 8);
            }

            if ($delCodigo === []) {
                continue;
            }

            $aciertos[] = $codigo;

            foreach ($delCodigo as $producto) {
                $encontrados[$producto->id] ??= $producto;
            }
        }

        $publicos = array_values(array_filter(
            $encontrados,
            static fn (ProductView $p): bool => $p->condition->isPublic(),
        ));

        return [$publicos, array_values(array_unique($aciertos)), $efectivo];
    }

    /** Arma la búsqueda estructurada a partir de lo que la visión observó. */
    private function construirQuery(ImageAnalysis $analysis, SearchQuery $baseQuery, array $rubros = []): SearchQuery
    {
        $query = clone $baseQuery;
        $query->fromVision = true;

        // El rubro primero: es lo que define qué atributos existen siquiera para
        // esta familia de piezas.
        if ($query->categoryIds === []) {
            $query->categoryIds = $rubros !== [] ? $rubros : $this->resolverRubros($analysis);
        }

        /*
         * Los atributos observados se suman a los que ya había en memoria; los
         * de la conversación mandan, porque el cliente los confirmó.
         *
         * Se normaliza el conjunto ENTERO, no sólo la mitad que vino de la foto.
         * La memoria guarda lo que se observó en turnos anteriores tal cual se
         * dijo, así que por ahí volvía a entrar lo que ya habíamos descartado:
         * un `voltage: "28V"` —que es la tensión de regulación grabada en la
         * pieza, no un valor que el catálogo use, donde los reguladores son de
         * 12V o 24V— dejaba la búsqueda en cero y arrastraba consigo al filtro
         * de pines, que era el bueno.
         */
        $observados = $this->normalizarAtributos($analysis->attributes, $query->categoryIds);

        $query->attributes = $this->normalizarAtributos(
            array_merge($observados, $query->attributes),
            $query->categoryIds,
        );

        /*
         * Se deja anotado cuáles salieron de mirar la foto y no de la boca del
         * cliente. Con la ficha vista de canto el modelo contó 3 pines donde hay
         * 5: si eso descarta, la pieza correcta desaparece del listado y no hay
         * pregunta que la recupere. Observar no puede borrar; sólo ordenar.
         */
        $query->observedAttributes = array_values(array_diff(
            array_keys($observados),
            array_keys(array_diff_key($query->attributes, $observados)),
        ));

        /*
         * La marca sólo se acepta si EXISTE en el catálogo.
         *
         * El modelo lee cualquier texto del encuadre, no sólo el de la pieza:
         * con una foto sobre el mostrador de BMH leyó el "B.M.H" escrito en la
         * madera y lo tomó como marca. Filtrar por eso deja la búsqueda en cero,
         * porque ningún producto tiene marca "BMH" —BMH es el vendedor—.
         */
        if ($query->brand === null && $analysis->brandGuess !== null) {
            $query->brand = $this->marcaQueExiste($analysis->brandGuess);
        }

        if ($query->rawText === null && $analysis->partType !== null) {
            $query->rawText = $analysis->partType;
        }

        return $query;
    }

    /**
     * Deja sólo atributos con valor COMPARABLE contra la base.
     *
     * El modelo describe en prosa: "2 principales visibles", "terminal de
     * conexión eléctrica tipo ficha". La base guarda "2", "M8", "12v". Un LIKE
     * con la frase entera no encuentra nada y —peor— descarta a todos los
     * candidatos que sí tenían el atributo cargado.
     *
     * Regla: para atributos de conteo/medida se extrae el número; para los de
     * texto se acepta sólo si es corto. Lo demás se tira: es descripción, no
     * dato.
     *
     * Además se descartan los atributos que el RUBRO no tiene definidos. Un
     * motor de arranque no tiene columna de terminales: filtrar por eso deja la
     * búsqueda en cero y arrastra al fallback, que tira también los filtros
     * buenos. Si el rubro no define el dato, el dato no filtra.
     *
     * @param  array<string,string>  $atributos
     * @param  list<int>  $rubros
     * @return array<string,string>
     */
    private function normalizarAtributos(array $atributos, array $rubros = []): array
    {
        $limpios = [];
        $slotsDelRubro = $this->slotsDe($rubros);

        foreach ($atributos as $clave => $valor) {
            $slot = \App\Domain\Catalog\LegacyAttributeMap::slotForKey((string) $clave);

            if ($slot === null) {
                continue;
            }

            if ($slotsDelRubro !== [] && ! in_array($slot, $slotsDelRubro, true)) {
                continue;
            }

            $tipo = \App\Domain\Catalog\LegacyAttributeMap::type($slot);
            $valor = trim($valor);

            if (in_array($tipo, [
                \App\Domain\Catalog\LegacyAttributeMap::TYPE_COUNT,
                \App\Domain\Catalog\LegacyAttributeMap::TYPE_DIMENSION,
                \App\Domain\Catalog\LegacyAttributeMap::TYPE_ELECTRICAL,
            ], true)) {
                if (preg_match('/\d+(?:[.,]\d+)?/', $valor, $m) !== 1) {
                    continue; // "2 principales visibles" → 2 ; "varios" → se descarta
                }

                $limpios[$clave] = str_replace(',', '.', $m[0]);

                continue;
            }

            // Texto: una frase descriptiva no sirve para filtrar.
            $palabras = count(preg_split('/\s+/', $valor) ?: []);

            if ($valor !== '' && $palabras <= 3 && mb_strlen($valor) <= 24) {
                $limpios[$clave] = $valor;
            }
        }

        return $this->losQueElCatalogoReconoce($limpios, $rubros);
    }

    /**
     * Deja sólo los atributos cuyo valor EXISTE en el rubro.
     *
     * Que el rubro tenga la columna no significa que el valor observado sea uno
     * de los que ahí se usan. El modelo describió la ficha como "5 pines" y el
     * catálogo las nombra "LIN", "L", "DFM": el filtro no achica la búsqueda, la
     * deja en cero, y entonces salta el respaldo que devuelve el rubro entero
     * —perdiendo también los filtros que sí servían—.
     *
     * Un atributo bueno como "5 pines" contamina así el resultado de "5 pines"
     * bien puesto en la columna PINES. Por eso se verifica cada valor por
     * separado antes de dejarlo entrar.
     *
     * @param  array<string,string>  $atributos
     * @param  list<int>  $rubros
     * @return array<string,string>
     */
    private function losQueElCatalogoReconoce(array $atributos, array $rubros): array
    {
        if ($rubros === [] || $atributos === []) {
            return $atributos;
        }

        $reconocidos = [];

        foreach ($atributos as $clave => $valor) {
            if ($this->catalog->searchByAttributes([$clave => $valor], $rubros, 1) !== []) {
                $reconocidos[$clave] = $valor;
            }
        }

        return $reconocidos;
    }

    /**
     * Slots con etiqueta en alguno de los rubros dados.
     *
     * @param  list<int>  $rubros
     * @return list<int>
     */
    private function slotsDe(array $rubros): array
    {
        $slots = [];

        foreach ($rubros as $id) {
            foreach ($this->catalog->category($id)?->attributeSlots ?? [] as $slot) {
                $slots[$slot] = true;
            }
        }

        return array_keys($slots);
    }

    /**
     * Devuelve la marca sólo si figura en el catálogo.
     *
     * Mismo principio que con los rubros: lo que la base no reconoce no es un
     * hecho y no puede filtrar.
     */
    private function marcaQueExiste(string $marca): ?string
    {
        $marca = mb_strtoupper(trim($marca));

        if ($marca === '' || mb_strlen($marca) < 2) {
            return null;
        }

        /*
         * Comparación por palabras enteras, no por substring: hay marcas de dos
         * o tres letras en el catálogo y con `str_contains` cualquier texto las
         * "contenía". "ACME MOTORS" no puede darse por válida porque alguna
         * marca corta aparezca adentro.
         */
        $palabrasLeidas = $this->familias->palabras($marca);

        if ($palabrasLeidas === []) {
            return null;
        }

        foreach ($this->catalog->brands() as $real) {
            $palabrasReales = $this->familias->palabras($real);

            if ($palabrasReales === []) {
                continue;
            }

            // Una de las dos tiene que estar entera dentro de la otra: "BOSCH"
            // vale para "TIPO BOSCH", pero "MOTORS" no valida "ACME MOTORS"
            // salvo que exista una marca cuyo nombre completo sea ése.
            if ($palabrasLeidas === $palabrasReales
                || array_intersect($palabrasReales, $palabrasLeidas) === $palabrasReales) {
                return $marca;
            }
        }

        return null;
    }

    /**
     * ¿La foto es de un rodamiento? Lo decide por lo que vio la IA (tipo de
     * pieza o pistas de rubro), no por el rubro ya resuelto: alcanza para
     * tratarlo distinto —el número es lo único que separa un rodamiento de
     * otro—.
     */
    private function esRodamiento(ImageAnalysis $analysis): bool
    {
        $texto = mb_strtolower((string) $analysis->partType.' '.implode(' ', $analysis->categoryHints));

        foreach (['rodamien', 'ruleman', 'rulemán', 'balero', 'bearing'] as $clave) {
            if (str_contains($texto, $clave)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Productos ligados a este código por una equivalencia que el equipo enseñó
     * en demo (ApprovedCorrectionService). Llena el hueco del cross-reference de
     * fabricante que el catálogo no tiene cargado.
     *
     * @return list<ProductView>
     */
    private function porEquivalenciaAprendida(string $codigo): array
    {
        $ids = $this->corrections->productIdsForLearnedCode($codigo);

        if ($ids === []) {
            return [];
        }

        return array_values(array_filter(
            $this->catalog->findMany($ids),
            static fn (ProductView $p): bool => $p->condition->isPublic(),
        ));
    }

    /**
     * Acerca los códigos del rubro que se parecen al que se leyó.
     *
     * @param  list<int>  $rubros
     * @param  list<Candidate>  $candidates
     * @return array{candidates: list<Candidate>, note: string}|array{}
     */
    private function sugerirPorCodigoParecido(ImageAnalysis $analysis, array $rubros, array $candidates): array
    {
        if ($rubros === [] || $analysis->visibleCodes === []) {
            return [];
        }

        foreach ($analysis->visibleCodes as $leido) {
            $parecidos = $this->familias->codigosParecidos((string) $leido, $rubros);

            if ($parecidos === []) {
                continue;
            }

            $elegido = $parecidos[0];

            // Si ya estaba en la lista se lo empuja arriba; si no, se lo trae.
            $encontrado = null;

            foreach ($candidates as $i => $candidate) {
                if ($candidate->product->code === $elegido) {
                    $encontrado = $i;
                    break;
                }
            }

            if ($encontrado === null) {
                $productos = $this->catalog->findByCode($elegido);

                if ($productos === []) {
                    continue;
                }

                $nuevos = $this->ranking->rank($productos, new SearchQuery(code: $elegido));

                if ($nuevos === []) {
                    continue;
                }

                $candidate = $nuevos[0];
                $candidates = [$candidate, ...$candidates];
            } else {
                $candidate = $candidates[$encontrado];
                $candidates = [$candidate, ...array_values(array_filter(
                    $candidates,
                    static fn (Candidate $c): bool => $c->product->code !== $elegido,
                ))];
            }

            $candidate->addSignal('code_near_match', (float) config('bmh.ranking.weights.partial_code', 35.0), 0.6);
            $candidate->matchedOn[] = 'número parecido al leído';

            return [
                'candidates' => $candidates,
                'note' => sprintf(
                    'Leí "%s" en la pieza, pero ese número no da con lo que muestra la foto. '
                    .'El más parecido que tenemos es %s. ¿Puede ser ese?',
                    $leido,
                    $elegido,
                ),
            ];
        }

        return [];
    }

    /**
     * ¿Lo que devolvió el código contradice lo que muestra la foto?
     *
     * Sólo se lo toma como contradicción cuando la foto es clara: si el modelo
     * no sabe bien qué pieza es, el código sigue siendo lo mejor que hay y el
     * equivocado bien puede ser el rubro.
     *
     * @param  list<ProductView>  $encontrados
     * @param  list<int>  $rubros
     */
    private function elCodigoContradiceLaFoto(array $encontrados, array $rubros, ImageAnalysis $analysis): bool
    {
        if ($rubros === [] || $analysis->confidence < self::CONFIANZA_PARA_DUDAR_DEL_CODIGO) {
            return false;
        }

        // Los atributos que la base reconoce como valores suyos: lo que la foto
        // mostró y el catálogo sabe comparar.
        $observado = $this->normalizarAtributos($analysis->attributes, $rubros);

        foreach ($encontrados as $producto) {
            if (! $this->contradice($producto, $rubros, $observado)) {
                return false;
            }
        }

        return true;
    }

    /**
     * ¿Este producto contradice lo que se ve en la foto?
     *
     * Dos formas de contradecir, y las dos aparecieron con fotos reales:
     *
     * - **Otra familia.** Se leyó "1175" en un regulador y el catálogo devolvió
     *   un inducido de arranque para Dodge.
     * - **Otro valor.** Se leyó "1775", que completado da REG40019: un regulador
     *   —el rubro coincide— pero de 2 pines y 12V, cuando en la foto se cuentan
     *   5 pines. Acá la familia no alcanza para darse cuenta; hay que mirar lo
     *   que se contó.
     *
     * La regla es asimétrica, como en el resto de la búsqueda: si el producto
     * tiene el dato cargado y no coincide, contradice; si no lo tiene cargado,
     * no dice nada y no se lo culpa por eso.
     *
     * @param  list<int>  $rubros
     * @param  array<string,string>  $observado
     */
    private function contradice(ProductView $producto, array $rubros, array $observado): bool
    {
        if (! in_array($producto->category?->id, $rubros, true)) {
            return true;
        }

        foreach ($producto->attributes as $atributo) {
            $esperado = $observado[$atributo->key] ?? null;

            if ($esperado === null || trim($atributo->value) === '') {
                continue;
            }

            if (! $this->mismoValor($atributo->value, $esperado)) {
                return true;
            }
        }

        return false;
    }

    /** Compara por número cuando los dos lo tienen; si no, por texto plegado. */
    private function mismoValor(string $delCatalogo, string $observado): bool
    {
        $unNumero = preg_match('/-?\d+(?:[.,]\d+)?/', $delCatalogo, $a) === 1
            ? (float) str_replace(',', '.', $a[0]) : null;
        $otroNumero = preg_match('/-?\d+(?:[.,]\d+)?/', $observado, $b) === 1
            ? (float) str_replace(',', '.', $b[0]) : null;

        if ($unNumero !== null && $otroNumero !== null) {
            return abs($unNumero - $otroNumero) < 0.01;
        }

        $plegar = static fn (string $v): string => mb_strtolower(trim($v));

        return str_contains($plegar($delCatalogo), $plegar($observado))
            || str_contains($plegar($observado), $plegar($delCatalogo));
    }

    /**
     * Traduce los rubros que sugirió la visión a ids reales del catálogo.
     *
     * Se pasa también el `part_type`: a veces la IA no llena `category_hints`
     * pero sí nombra la pieza, y con eso alcanza.
     *
     * @return list<int>
     */
    private function resolverRubros(ImageAnalysis $analysis): array
    {
        $sugerencias = $analysis->categoryHints;

        if ($analysis->partType !== null) {
            $sugerencias[] = $analysis->partType;
        }

        return $this->familias->rubros($sugerencias);
    }

    /**
     * "A", "A" y "B", "A", "B" y "C" — para que la nota se lea como la diría
     * una persona y no como un array.
     *
     * @param  list<string>  $items
     */
    private function enumerar(array $items): string
    {
        $items = array_values(array_map(static fn (string $i): string => '"'.$i.'"', $items));

        if (count($items) <= 1) {
            return $items[0] ?? '';
        }

        $ultimo = array_pop($items);

        return implode(', ', $items).' y '.$ultimo;
    }

    /**
     * Segunda pasada multimodal: la foto del cliente contra las de catálogo.
     *
     * Se consideran las fotos de galería, no sólo la portada. En BMH es común
     * que una segunda imagen incluya las cotas, aunque la ficha no las tenga
     * transcritas como atributos.
     *
     * @param  list<Candidate>  $candidates
     * @return array{candidates: list<Candidate>, note: ?string}|null
     */
    /**
     * `verified` es false cuando el modelo vio las fotos y ninguna coincide
     * con claridad; entonces los candidatos vuelven sin señal visual.
     *
     * `$ejemplos` son fotos reales enseñadas por el equipo (id de producto => rutas).
     *
     * @param  array<int, list<string>>  $ejemplos
     * @return array{candidates: list<Candidate>, note: ?string, verified: bool}|null
     */
    private function compararImagenes(
        AiProviderInterface $provider,
        string $customerImagePath,
        array $candidates,
        array $ejemplos = [],
    ): ?array {
        // Sólo candidatos que tengan imagen en disco: comparar contra un
        // placeholder no dice nada. Se intercala una foto por producto antes
        // de tomar una segunda, para que una galería extensa no desplace a los
        // demás candidatos. Las fotos con medidas suelen seguir a la portada.
        $conImagen = [];
        $porProducto = max(1, (int) config('bmh.vision.comparison_images_per_product', 3));
        $limite = $this->maxComparisonImages();
        $productos = array_slice(
            $candidates,
            0,
            max(1, (int) config('bmh.vision.comparison_candidate_limit', 12)),
        );
        $galerias = array_map(
            static fn (Candidate $candidate): array => [
                'candidate' => $candidate,
                'images' => array_slice($candidate->product->images, 0, $porProducto),
            ],
            $productos,
        );

        // Primero las fotos reales enseñadas (una por producto): un candidato con
        // ejemplo no puede quedar afuera porque la galería del catálogo llenó los
        // lugares. $ejemplos: id de producto => rutas absolutas.
        foreach ($productos as $candidate) {
            $ruta = $ejemplos[$candidate->product->id][0] ?? null;

            if (is_string($ruta) && is_file($ruta) && count($conImagen) < $limite) {
                $conImagen[] = ['candidate' => $candidate, 'path' => $ruta];
            }
        }

        for ($position = 0; $position < $porProducto && count($conImagen) < $limite; $position++) {
            foreach ($galerias as $galeria) {
                $archivo = $galeria['images'][$position] ?? null;

                if (! is_string($archivo) || $archivo === '') {
                    continue;
                }

                $ruta = $this->images->absolutePath($archivo);

                if (is_file($ruta)) {
                    $conImagen[] = ['candidate' => $galeria['candidate'], 'path' => $ruta];
                }

                if (count($conImagen) >= $limite) {
                    break;
                }
            }
        }

        // Una única foto del catálogo alcanza para comprobar el caso más
        // simple: cliente y catálogo muestran la misma pieza.
        if ($conImagen === []) {
            return null;
        }

        try {
            $resultado = $provider->compareImages(
                $customerImagePath,
                array_map(static fn (array $c): string => $c['path'], $conImagen),
                ImageAnalysisSchema::comparisonSystemPrompt(),
                ImageAnalysisSchema::comparisonJsonSchema(),
            );
        } catch (\Throwable $e) {
            Log::warning('bmh.ai.vision.compare_failed', ['exception' => $e::class]);

            return null;
        }

        if ($resultado === []) {
            return null;
        }

        /** @var array<int,float> $similitudesPorReferencia */
        $similitudesPorReferencia = [];

        foreach ((array) ($resultado['ranking'] ?? []) as $fila) {
            $ref = (int) ($fila['ref'] ?? -1);

            if (isset($conImagen[$ref])) {
                $similitudesPorReferencia[$ref] = max(0.0, min(1.0, (float) ($fila['similarity'] ?? 0)));
            }
        }

        $mejor = $resultado['best_match'];

        if (is_int($mejor) && isset($conImagen[$mejor])) {
            $similitudesPorReferencia[$mejor] = max(
                $similitudesPorReferencia[$mejor] ?? 0.0,
                max(0.0, min(1.0, (float) ($resultado['similarity'] ?? 0))),
            );
        }

        if ($similitudesPorReferencia === []) {
            return ['candidates' => $candidates, 'note' => 'Comparé las fotos pero ninguna coincide con claridad.', 'verified' => false];
        }

        $similitudesPorReferencia = array_filter(
            $similitudesPorReferencia,
            fn (float $similitud): bool => $this->shouldAddVisualSimilaritySignal($similitud),
        );

        if ($similitudesPorReferencia === []) {
            return ['candidates' => $candidates, 'note' => 'Comparé las fotos pero ninguna coincide con claridad.', 'verified' => false];
        }

        // Un candidato puede aportar varias fotos. Conservamos solamente el
        // mejor parecido de su galería: sumar una señal por cada ángulo haría
        // que gane por cantidad de fotos, no por evidencia.
        $similitudes = [];

        foreach ($similitudesPorReferencia as $ref => $similitud) {
            $productId = $conImagen[$ref]['candidate']->product->id;
            $similitudes[$productId] = max($similitudes[$productId] ?? 0.0, $similitud);
        }

        // La similitud entra como una señal más del ranking, con su peso bajo.
        // No reordena por sí sola: si otro candidato tiene un código exacto,
        // sigue ganando.
        $peso = (float) config('bmh.ranking.weights.vision_similarity', 3.0);

        foreach ($candidates as $candidate) {
            $similitud = $similitudes[$candidate->product->id] ?? null;

            if ($similitud === null) {
                continue;
            }

            $candidate->addSignal('vision_similarity', $peso, $similitud);
            $candidate->matchedOn[] = 'parecido visual validado contra la galería';
        }

        // Por confianza y, a igual confianza, por puntaje. Sólo por puntaje, una
        // pieza que el modelo confirmó con claridad (confianza >= 0,5) quedaba
        // debajo de otras sin confirmar que sumaban un bono de texto.
        usort($candidates, static fn (Candidate $a, Candidate $b): int => [$b->confidence(), $b->score] <=> [$a->confidence(), $a->score]);

        /*
         * El modelo razona sobre "el candidato 3" porque así se le presentaron
         * las fotos. Ese número no significa nada para el cliente y encima no
         * coincide con el orden final, así que se traduce al código de la pieza
         * antes de mostrarlo.
         */
        $razon = trim((string) ($resultado['reason'] ?? ''));

        foreach ($conImagen as $ref => $fila) {
            $razon = preg_replace(
                '/\b(el |la )?candidato\s*'.$ref.'\b/iu',
                'el '.$fila['candidate']->product->code,
                $razon,
            ) ?? $razon;
        }

        // Si quedó alguna referencia por índice que no supimos traducir, mejor
        // no mostrar la explicación que mostrar una que confunde.
        if (preg_match('/\bcandidato\s*\d/iu', $razon) === 1) {
            $razon = '';
        }

        return [
            'candidates' => $candidates,
            'note' => $razon === '' ? null : 'Comparando las fotos: '.mb_substr($razon, 0, 180),
            'verified' => true,
        ];
    }

    /**
     * Candidatos que aporta lo que el equipo enseñó: productos del rubro con una
     * foto real guardada (👎 con código correcto, 👍 o «Enseñar» del panel).
     * Sólo los hace aparecer y les da su foto para comparar: sin confirmación
     * visual no suman nada, así que no desplazan a los demás.
     *
     * @param  list<int>  $categoryIds
     * @return array{candidates: list<Candidate>, paths: array<int, list<string>>}
     */
    private function ejemplosEnsenados(array $categoryIds): array
    {
        $candidates = [];
        $paths = [];
        $peso = (float) config('bmh.ranking.weights.taught_example', 3.0);

        foreach ($this->corrections->taughtExamples($categoryIds, 6) as $ejemplo) {
            $candidate = new Candidate($ejemplo['product']);
            // Es del rubro, como el resto de la lista: mismo puntaje base.
            $candidate->addSignal('category_match', (float) config('bmh.ranking.weights.category_match', 6.0));
            $candidate->addSignal('taught_example', $peso);
            $candidate->matchedOn[] = 'foto real enseñada por el equipo';
            $candidates[] = $candidate;
            $paths[$ejemplo['product']->id] = [$ejemplo['path']];
        }

        return ['candidates' => $candidates, 'paths' => $paths];
    }

    /**
     * ¿Alguno de los candidatos del índice tiene una huella casi idéntica a la
     * foto? Con 3 bits o menos de diferencia (de 128) es la misma imagen, y ahí
     * la comparación visual no puede vetar: una captura recortada del catálogo
     * puede verse distinta para el modelo y seguir siendo esa foto.
     *
     * @param  list<Candidate>  $indexed
     */
    private function huellaCasiIdentica(array $indexed): bool
    {
        $peso = (float) config('bmh.ranking.weights.catalog_image_fingerprint', 60.0);

        foreach ($indexed as $candidate) {
            if ($peso > 0.0 && ($candidate->signals['catalog_image_fingerprint'] ?? 0.0) / $peso >= 0.97) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<Candidate>
     */
    private function candidatesFromCatalogImageIndex(string $customerImagePath): array
    {
        $matches = $this->catalogImageIndex->matches($customerImagePath);

        if ($matches === []) {
            return [];
        }

        $products = [];

        foreach ($this->catalog->findMany(array_column($matches, 'product_id')) as $product) {
            $products[$product->id] = $product;
        }

        $candidates = [];
        $weight = (float) config('bmh.ranking.weights.catalog_image_fingerprint', 60.0);

        foreach ($matches as $match) {
            $product = $products[$match['product_id']] ?? null;

            if ($product === null) {
                continue;
            }

            $candidate = new Candidate($product);
            $candidate->addSignal('catalog_image_fingerprint', $weight, $match['strength']);
            $candidate->matchedOn[] = 'coincidencia visual con una imagen del catálogo';
            $candidates[] = $candidate;
        }

        return $candidates;
    }

    /**
     * Candidatos por parecido de DESCRIPCIÓN (embeddings). No es un match duro:
     * entran al pool para que la comparación visual y el cliente confirmen, sin
     * aportar piso de confianza por sí solos.
     *
     * @return list<Candidate>
     */
    private function candidatesFromDescriptionEmbeddings(ImageAnalysis $analysis): array
    {
        $matches = $this->descriptionIndex->matches($analysis);

        if ($matches === []) {
            return [];
        }

        $products = [];

        foreach ($this->catalog->findMany(array_column($matches, 'product_id')) as $product) {
            $products[$product->id] = $product;
        }

        $weight = (float) config('bmh.ranking.weights.catalog_description', 40.0);
        $candidates = [];

        foreach ($matches as $match) {
            $product = $products[$match['product_id']] ?? null;

            if ($product === null) {
                continue;
            }

            $candidate = new Candidate($product);
            $candidate->addSignal('catalog_description', $weight, $match['similarity']);
            $candidate->matchedOn[] = 'parecido con una foto del catálogo';
            $candidates[] = $candidate;
        }

        return $candidates;
    }

    private function shouldAddVisualSimilaritySignal(float $similarity): bool
    {
        $threshold = max(0.0, min(
            1.0,
            (float) config('bmh.vision.min_similarity_signal', 0.6),
        ));

        return $similarity >= $threshold;
    }

    private function maxComparisonImages(): int
    {
        return max(1, min(24, (int) config('bmh.vision.comparison_max_images', 12)));
    }
}
