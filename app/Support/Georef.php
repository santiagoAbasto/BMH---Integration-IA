<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Provincias y localidades de Argentina, con los mismos ids y nombres que la API georef del Estado
 * (apis.datos.gob.ar/georef), pero leídas de una copia local (resources/data/georef-argentina.json, de
 * infra.datos.gob.ar/georef). Antes cada página las pedía a la API con file_get_contents y, cuando la API se
 * cayó (521), /pedidos, el checkout, el registro y los clientes daban error 500.
 */
final class Georef
{
    private const ARCHIVO = 'data/georef-argentina.json';

    /** @var array{provincias: list<array{id: string, nombre: string}>, localidades: array<string, list<string>>}|null */
    private static ?array $datos = null;

    /**
     * Las 24 provincias ordenadas por nombre, como `provincias?orden=nombre` de la API.
     *
     * @return list<array{id: string, nombre: string}>
     */
    public static function provincias(): array
    {
        return self::datos()['provincias'];
    }

    /** Nombre de la provincia por su id de georef («02» → «Ciudad Autónoma de Buenos Aires»); '' si no existe. */
    public static function nombreProvincia(?string $id): string
    {
        foreach (self::provincias() as $provincia) {
            if ($provincia['id'] === (string) $id) {
                return $provincia['nombre'];
            }
        }

        return '';
    }

    /**
     * Las localidades de una provincia ordenadas por nombre, con la forma de la API (`[['nombre' => …], …]`).
     * Si se pasa `$actual` y no está en la lista (un dato cargado antes), va primera, para que el formulario no
     * la cambie sin que nadie lo note.
     *
     * @return list<array{nombre: string}>
     */
    public static function localidades(?string $provincia, ?string $actual = null): array
    {
        $nombres = self::datos()['localidades'][(string) $provincia] ?? [];
        $actual = trim((string) $actual);

        if ($actual !== '' && ! in_array($actual, $nombres, true)) {
            array_unshift($nombres, $actual);
        }

        return array_map(static fn (string $nombre): array => ['nombre' => $nombre], $nombres);
    }

    /** @return array{provincias: list<array{id: string, nombre: string}>, localidades: array<string, list<string>>} */
    private static function datos(): array
    {
        if (self::$datos === null) {
            $json = json_decode((string) file_get_contents(resource_path(self::ARCHIVO)), true);
            self::$datos = [
                'provincias' => $json['provincias'] ?? [],
                'localidades' => $json['localidades'] ?? [],
            ];
        }

        return self::$datos;
    }
}
