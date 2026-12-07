<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Georef;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Localidades de una provincia para los selects (checkout, registro, datos del cliente y clientes del panel).
 * Responde con la forma de apis.datos.gob.ar/georef (`{"localidades": [{"nombre": …}]}`), pero desde la copia
 * local: si la API del Estado se cae, los formularios siguen andando.
 */
final class GeorefController extends Controller
{
    public function localidades(Request $request): JsonResponse
    {
        $provincia = (string) $request->query('provincia', '');
        $localidades = preg_match('/^\d{2}$/', $provincia) ? Georef::localidades($provincia) : [];

        return response()
            ->json(['localidades' => $localidades], 200, [], JSON_UNESCAPED_UNICODE)
            ->setPublic()
            ->setMaxAge(86400);
    }
}
