<?php

require_once __DIR__ . "/autenticacion.php";
exigirUsuario();

require_once __DIR__ . "/conexion.php";

/*
 * ============================================================
 * CONFIGURACIÓN 5ETOOLS
 * ============================================================
 *
 * 5etools almacena los datos en JSON.
 *
 * Ejemplos:
 *   /data/feats.json
 *   /data/items.json
 *   /data/backgrounds.json
 *   /data/races.json
 *   /data/spells/...
 *   /data/class/...
 *
 * Las entidades contienen normalmente un array "entries",
 * que es el texto que utilizaremos como description.
 */

const FIVEETOOLS_BASE_URL = "https://5e.tools/data/";

/*
 * Cache en memoria para no descargar el mismo JSON varias veces
 * durante una exportación.
 */
$cache5eTools = [];


/*
 * ============================================================
 * 1. FUNCIONES AUXILIARES
 * ============================================================
 */

/**
 * Descarga un JSON desde 5etools.
 */
function cargarJson5eTools(string $url): ?array
{
    global $cache5eTools;

    if (isset($cache5eTools[$url])) {
        return $cache5eTools[$url];
    }
    
    $context = stream_context_create([
        "http" => [
            "method" => "GET",
            "timeout" => 10,
            "header" =>
                "User-Agent: RolForge/1.0\r\n" .
                "Accept: application/json\r\n"
        ]
    ]);

    $contenido = @file_get_contents($url, false, $context);

    if ($contenido === false) {
        error_log(
            "RolForge WARNING: No se pudo descargar 5etools: " . $url
        );

        $cache5eTools[$url] = null;

        return null;
    }

    $json = json_decode($contenido, true);

    if (!is_array($json)) {
        error_log(
            "RolForge WARNING: JSON inválido recibido desde 5etools: " . $url
        );

        $cache5eTools[$url] = null;

        return null;
    }

    $cache5eTools[$url] = $json;

    return $json;
}


/**
 * Normaliza nombres para comparar.
 */
function normalizarNombre(string $nombre): string
{
    $nombre = trim($nombre);

    if (function_exists("iconv")) {
        $normalizado = @iconv(
            "UTF-8",
            "ASCII//TRANSLIT//IGNORE",
            $nombre
        );

        if ($normalizado !== false) {
            $nombre = $normalizado;
        }
    }

    return strtolower(
        preg_replace(
            "/[^a-zA-Z0-9]+/",
            " ",
            $nombre
        )
    );
}


/**
 * Busca recursivamente entidades dentro de un JSON.
 *
 * Permite trabajar tanto con:
 *
 * {
 *   "feat": [...]
 * }
 *
 * como con:
 *
 * {
 *   "background": [...]
 * }
 *
 * o estructuras más profundas.
 */
function buscarEntidadEnJson(
    array $datos,
    string $nombre,
    ?string $source = null
): ?array
{
    $nombreBuscado = normalizarNombre($nombre);

    foreach ($datos as $clave => $valor) {

        if (!is_array($valor)) {
            continue;
        }

        /*
         * ¿Es una entidad?
         */
        if (
            isset($valor["name"]) &&
            is_string($valor["name"])
        ) {

            $mismoNombre =
                normalizarNombre($valor["name"]) ===
                $nombreBuscado;

            if ($mismoNombre) {

                /*
                 * Si conocemos source, lo usamos para
                 * evitar coger una versión equivocada.
                 */
                if (
                    $source !== null &&
                    isset($valor["source"])
                ) {

                    if (
                        strtoupper(trim($valor["source"])) !==
                        strtoupper(trim($source))
                    ) {
                        /*
                         * No descartamos todavía.
                         * Puede ser una copia/reimpresión.
                         */
                    } else {
                        return $valor;
                    }

                } else {
                    return $valor;
                }
            }
        }

        /*
         * Buscar dentro de arrays/objetos hijos.
         */
        $resultado = buscarEntidadEnJson(
            $valor,
            $nombre,
            $source
        );

        if ($resultado !== null) {
            return $resultado;
        }
    }

    return null;
}


/**
 * Convierte "entries" de 5etools a texto/HTML sencillo.
 *
 * 5etools puede tener:
 * - strings
 * - arrays
 * - objects con type=list
 * - objects con type=item
 * - objects con entries
 * - tablas
 *
 * No intentamos reproducir el renderer completo de 5etools.
 * Solo generamos una descripción utilizable por Foundry.
 */
function convertirEntriesADescripcion($entries): string
{
    if ($entries === null) {
        return "";
    }

    if (is_string($entries)) {
        return trim($entries);
    }

    if (!is_array($entries)) {
        return "";
    }

    $resultado = [];

    foreach ($entries as $entrada) {

        /*
         * Texto directo.
         */
        if (is_string($entrada)) {
            $texto = trim($entrada);

            if ($texto !== "") {
                $resultado[] = $texto;
            }

            continue;
        }

        if (!is_array($entrada)) {
            continue;
        }

        /*
         * Entrada con "entries".
         */
        if (isset($entrada["entries"])) {

            $texto = convertirEntriesADescripcion(
                $entrada["entries"]
            );

            if ($texto !== "") {

                if (
                    isset($entrada["name"]) &&
                    is_string($entrada["name"])
                ) {
                    $resultado[] =
                        "<strong>" .
                        htmlspecialchars(
                            $entrada["name"],
                            ENT_QUOTES | ENT_SUBSTITUTE,
                            "UTF-8"
                        ) .
                        "</strong><br>" .
                        $texto;
                } else {
                    $resultado[] = $texto;
                }
            }

            continue;
        }

        /*
         * Listas.
         */
        if (
            isset($entrada["type"]) &&
            $entrada["type"] === "list" &&
            isset($entrada["items"]) &&
            is_array($entrada["items"])
        ) {

            $items = [];

            foreach ($entrada["items"] as $item) {

                if (is_string($item)) {
                    $items[] = "<li>" . $item . "</li>";
                } elseif (is_array($item)) {

                    $textoItem = convertirEntriesADescripcion(
                        $item["entries"] ??
                        $item["items"] ??
                        $item
                    );

                    if ($textoItem !== "") {
                        $items[] =
                            "<li>" .
                            $textoItem .
                            "</li>";
                    }
                }
            }

            if (!empty($items)) {
                $resultado[] =
                    "<ul>" .
                    implode("", $items) .
                    "</ul>";
            }

            continue;
        }

        /*
         * Tablas.
         */
        if (
            isset($entrada["type"]) &&
            $entrada["type"] === "table"
        ) {

            $tabla = "";

            if (
                isset($entrada["caption"]) &&
                is_string($entrada["caption"])
            ) {
                $tabla .=
                    "<p><strong>" .
                    htmlspecialchars(
                        $entrada["caption"],
                        ENT_QUOTES | ENT_SUBSTITUTE,
                        "UTF-8"
                    ) .
                    "</strong></p>";
            }

            if (
                isset($entrada["rows"]) &&
                is_array($entrada["rows"])
            ) {

                $tabla .= "<table>";

                if (
                    isset($entrada["colLabels"]) &&
                    is_array($entrada["colLabels"])
                ) {
                    $tabla .= "<thead><tr>";

                    foreach ($entrada["colLabels"] as $label) {
                        $tabla .=
                            "<th>" .
                            htmlspecialchars(
                                (string)$label,
                                ENT_QUOTES | ENT_SUBSTITUTE,
                                "UTF-8"
                            ) .
                            "</th>";
                    }

                    $tabla .= "</tr></thead>";
                }

                $tabla .= "<tbody>";

                foreach ($entrada["rows"] as $fila) {

                    if (!is_array($fila)) {
                        continue;
                    }

                    $tabla .= "<tr>";

                    foreach ($fila as $celda) {

                        $tabla .=
                            "<td>" .
                            htmlspecialchars(
                                (string)$celda,
                                ENT_QUOTES | ENT_SUBSTITUTE,
                                "UTF-8"
                            ) .
                            "</td>";
                    }

                    $tabla .= "</tr>";
                }

                $tabla .= "</tbody></table>";
            }

            if ($tabla !== "") {
                $resultado[] = $tabla;
            }

            continue;
        }

        /*
         * Cualquier otra estructura desconocida:
         * intentamos seguir buscando contenido.
         */
        $texto = convertirEntriesADescripcion($entrada);

        if ($texto !== "") {
            $resultado[] = $texto;
        }
    }

    return implode("<br>", $resultado);
}


/**
 * Obtiene la descripción de una entidad de 5etools.
 */
function obtenerDescripcion5eTools(
    string $tipo,
    string $nombre,
    ?string $source = null
): ?string
{
    $tipoNormalizado = strtolower(
        trim($tipo)
    );

    /*
     * --------------------------------------------------------
     * Mapa de archivos principales
     * --------------------------------------------------------
     */
    $archivos = [
        "feat" => [
            "feats.json"
        ],

        "feats" => [
            "feats.json"
        ],

        "background" => [
            "backgrounds.json"
        ],

        "backgrounds" => [
            "backgrounds.json"
        ],

        "race" => [
            "races.json"
        ],

        "species" => [
            "races.json"
        ],

        "especie" => [
            "races.json"
        ],

        "class" => [
            "class/index.json"
        ],

        "clase" => [
            "class/index.json"
        ],

        "subclass" => [
            "class/index.json"
        ],

        "subclase" => [
            "class/index.json"
        ],

        "spell" => [
            "spells/index.json"
        ],

        "spells" => [
            "spells/index.json"
        ],

        "hechizo" => [
            "spells/index.json"
        ],

        "item" => [
            "items.json"
        ],

        "items" => [
            "items.json"
        ],

        "object" => [
            "items.json"
        ],

        "objeto" => [
            "items.json"
        ],

        "feature" => [
            "optionalfeatures.json"
        ],

        "features" => [
            "optionalfeatures.json"
        ],

        "rasgo" => [
            "optionalfeatures.json"
        ]
    ];

    /*
     * --------------------------------------------------------
     * SPELLS
     * --------------------------------------------------------
     *
     * Los hechizos están separados por source.
     */
    if (
        in_array(
            $tipoNormalizado,
            ["spell", "spells", "hechizo"],
            true
        )
    ) {

        $index = cargarJson5eTools(
            FIVEETOOLS_BASE_URL .
            "spells/index.json"
        );

        if ($index !== null && $source !== null) {

            /*
             * Primero intentamos source exacto.
             */
            foreach ($index as $sourceKey => $archivo) {

                if (
                    strtoupper($sourceKey) ===
                    strtoupper($source)
                ) {

                    $datos = cargarJson5eTools(
                        FIVEETOOLS_BASE_URL .
                        "spells/" .
                        $archivo
                    );

                    if ($datos !== null) {

                        $entidad =
                            buscarEntidadEnJson(
                                $datos,
                                $nombre,
                                $source
                            );

                        if ($entidad !== null) {

                            return convertirEntriesADescripcion(
                                $entidad["entries"] ?? []
                            );
                        }
                    }
                }
            }
        }

        /*
         * Fallback: buscar en todos los archivos de spells.
         */
        if ($index !== null) {

            foreach ($index as $archivo) {

                $datos = cargarJson5eTools(
                    FIVEETOOLS_BASE_URL .
                    "spells/" .
                    $archivo
                );

                if ($datos === null) {
                    continue;
                }

                $entidad =
                    buscarEntidadEnJson(
                        $datos,
                        $nombre,
                        $source
                    );

                if ($entidad !== null) {

                    return convertirEntriesADescripcion(
                        $entidad["entries"] ?? []
                    );
                }
            }
        }

        return null;
    }


    /*
     * --------------------------------------------------------
     * CLASSES / SUBCLASSES
     * --------------------------------------------------------
     */
    if (
        in_array(
            $tipoNormalizado,
            [
                "class",
                "clase",
                "subclass",
                "subclase"
            ],
            true
        )
    ) {

        /*
         * Si conocemos el nombre de la clase,
         * normalmente coincide con el nombre del archivo.
         */
        $nombreArchivo = strtolower(
            preg_replace(
                "/[^a-z0-9]+/",
                "",
                $nombre
            )
        );

        $posibles = [
            "class/" .
            "class-" .
            $nombreArchivo .
            ".json"
        ];

        /*
         * También cargamos el índice para localizar
         * correctamente clases con nombres especiales.
         */
        $index = cargarJson5eTools(
            FIVEETOOLS_BASE_URL .
            "class/index.json"
        );

        if ($index !== null) {

            foreach ($index as $clave => $archivo) {

                if (
                    normalizarNombre($clave) ===
                    normalizarNombre($nombre)
                ) {
                    $posibles[] =
                        "class/" . $archivo;
                }
            }
        }

        foreach ($posibles as $archivo) {

            $datos = cargarJson5eTools(
                FIVEETOOLS_BASE_URL .
                $archivo
            );

            if ($datos === null) {
                continue;
            }

            $entidad =
                buscarEntidadEnJson(
                    $datos,
                    $nombre,
                    $source
                );

            if ($entidad !== null) {

                return convertirEntriesADescripcion(
                    $entidad["entries"] ?? []
                );
            }
        }

        /*
         * Último recurso: recorrer todas las clases.
         */
        if ($index !== null) {

            foreach ($index as $archivo) {

                $datos = cargarJson5eTools(
                    FIVEETOOLS_BASE_URL .
                    "class/" .
                    $archivo
                );

                if ($datos === null) {
                    continue;
                }

                $entidad =
                    buscarEntidadEnJson(
                        $datos,
                        $nombre,
                        $source
                    );

                if ($entidad !== null) {

                    return convertirEntriesADescripcion(
                        $entidad["entries"] ?? []
                    );
                }
            }
        }

        return null;
    }


    /*
     * --------------------------------------------------------
     * RESTO DE ENTIDADES
     * --------------------------------------------------------
     */
    if (isset($archivos[$tipoNormalizado])) {

        foreach ($archivos[$tipoNormalizado] as $archivo) {

            $datos = cargarJson5eTools(
                FIVEETOOLS_BASE_URL .
                $archivo
            );

            if ($datos === null) {
                continue;
            }

            $entidad =
                buscarEntidadEnJson(
                    $datos,
                    $nombre,
                    $source
                );

            if ($entidad !== null) {

                /*
                 * Algunas entidades pueden tener
                 * "entries", "description" o similares.
                 */
                if (isset($entidad["entries"])) {

                    return convertirEntriesADescripcion(
                        $entidad["entries"]
                    );
                }

                if (
                    isset($entidad["description"]) &&
                    is_string($entidad["description"])
                ) {
                    return trim(
                        $entidad["description"]
                    );
                }
            }
        }
    }


    return null;
}


/**
 * Añade la descripción procedente de 5etools
 * a una entidad.
 */
function completarDescripcionEntidad(
    array $entidad,
    string $nombreCampo,
    string $tipoCampo
): array
{
    $nombre = trim(
        (string)($entidad[$nombreCampo] ?? "")
    );

    $source = isset($entidad["source"])
        ? trim((string)$entidad["source"])
        : null;

    if ($nombre === "") {
        $entidad["description"] = "";
        return $entidad;
    }

    $descripcion =
        obtenerDescripcion5eTools(
            $tipoCampo,
            $nombre,
            $source
        );

    if (
        $descripcion === null ||
        trim($descripcion) === ""
    ) {

        $entidad["description"] = "";

        error_log(
            "RolForge WARNING: No se encontró descripción en 5etools para '" .
            $nombre .
            "' " .
            "(tipo=" . $tipoCampo .
            ", source=" . ($source ?? "null") .
            ")"
        );

    } else {

        $entidad["description"] = $descripcion;
    }

    return $entidad;
}


/*
 * ============================================================
 * 2. OBTENER ID DEL PERSONAJE
 * ============================================================
 */

$id = filter_input(
    INPUT_GET,
    "id",
    FILTER_VALIDATE_INT,
    ["options" => ["min_range" => 1]]
);

if (!$id) {
    http_response_code(404);
    die("Personaje no encontrado.");
}


/*
 * ============================================================
 * 3. COMPROBAR QUE PERTENECE AL USUARIO
 * ============================================================
 */

$consulta = $conexion->prepare(
    "SELECT *
     FROM characters
     WHERE id = ? AND user_id = ?"
);

$consulta->execute([
    $id,
    $_SESSION["usuario_id"]
]);

$personaje = $consulta->fetch(PDO::FETCH_ASSOC);

if (!$personaje) {
    http_response_code(404);
    die("Personaje no encontrado.");
}


/*
 * ============================================================
 * 4. OBTENER DATOS RELACIONADOS
 * ============================================================
 *
 * IMPORTANTE:
 *
 * NO buscamos description en MySQL.
 *
 * La descripción se obtiene posteriormente de 5etools.
 */

$consultas = [

    "entities" => "
        SELECT
            entity_type,
            entity_name,
            source,
            source_id
        FROM character_entities
        WHERE character_id = ?
        ORDER BY id
    ",

    "choices" => "
        SELECT
            source_type,
            source_id,
            choice_key,
            value,
            value_source,
            value_source_id
        FROM character_choices
        WHERE character_id = ?
        ORDER BY id
    ",

    "skills" => "
        SELECT
            skill,
            proficient,
            expertise,
            bonus
        FROM character_skills
        WHERE character_id = ?
        ORDER BY id
    ",

    "proficiencies" => "
        SELECT
            proficiency_type,
            name,
            source,
            source_id
        FROM character_proficiencies
        WHERE character_id = ?
        ORDER BY id
    ",

    "spells" => "
        SELECT
            name,
            source,
            source_id,
            prepared
        FROM character_spells
        WHERE character_id = ?
        ORDER BY id
    ",

    "items" => "
        SELECT
            name,
            source,
            source_id,
            quantity,
            equipped
        FROM character_items
        WHERE character_id = ?
        ORDER BY id
    ",

    "additional_data" => "
        SELECT
            data_key,
            data
        FROM character_data
        WHERE character_id = ?
        ORDER BY id
    "
];

$datos = [];

foreach ($consultas as $nombre => $sql) {

    $consulta = $conexion->prepare($sql);
    $consulta->execute([$id]);

    $datos[$nombre] =
        $consulta->fetchAll(PDO::FETCH_ASSOC);
}


/*
 * ============================================================
 * 5. OBTENER DESCRIPCIONES DESDE 5ETOOLS
 * ============================================================
 */

/*
 * ENTIDADES
 *
 * Ejemplos:
 *   species
 *   race
 *   background
 *   class
 *   subclass
 *   feat
 *   feature
 */
foreach ($datos["entities"] as &$entidad) {

    $tipo =
        strtolower(
            trim(
                (string)($entidad["entity_type"] ?? "")
            )
        );

    /*
     * Normalización de nombres de tipos.
     */
    $tipoMapeado = match ($tipo) {

        "species",
        "especie",
        "race",
        "raza" =>
            "species",

        "background",
        "backgrounds",
        "trasfondo" =>
            "background",

        "class",
        "clase" =>
            "class",

        "subclass",
        "subclase" =>
            "subclass",

        "feat",
        "feats",
        "dote" =>
            "feat",

        "feature",
        "features",
        "feature" =>
            "feature",

        default =>
            $tipo
    };

    $entidad =
        completarDescripcionEntidad(
            $entidad,
            "entity_name",
            $tipoMapeado
        );
}

unset($entidad);


/*
 * HECHIZOS
 */
foreach ($datos["spells"] as &$hechizo) {

    $hechizo =
        completarDescripcionEntidad(
            $hechizo,
            "name",
            "spell"
        );
}

unset($hechizo);


/*
 * OBJETOS
 */
foreach ($datos["items"] as &$objeto) {

    $objeto =
        completarDescripcionEntidad(
            $objeto,
            "name",
            "item"
        );
}

unset($objeto);


/*
 * ============================================================
 * 6. LIMPIAR DATOS DEL PERSONAJE
 * ============================================================
 */

$camposOcultos = [
    "id",
    "user_id",
    "created_at",
    "updated_at"
];

$character = [];

foreach ($personaje as $campo => $valor) {

    if (
        in_array(
            $campo,
            $camposOcultos,
            true
        )
    ) {
        continue;
    }

    if (is_string($valor)) {

        $jsonValor =
            json_decode(
                $valor,
                true
            );

        if (
            json_last_error() === JSON_ERROR_NONE &&
            is_array($jsonValor)
        ) {
            $valor = $jsonValor;
        }
    }

    $character[$campo] = $valor;
}


/*
 * ============================================================
 * 7. PROCESAR DATOS ADICIONALES
 * ============================================================
 */

$additionalData = [];

foreach ($datos["additional_data"] as $fila) {

    $valor = $fila["data"];

    $jsonValor =
        json_decode(
            $valor,
            true
        );

    if (
        json_last_error() === JSON_ERROR_NONE
    ) {
        $valor = $jsonValor;
    }

    $additionalData[
        $fila["data_key"]
    ] = $valor;
}


/*
 * ============================================================
 * 8. CONSTRUIR ROLFORGE JSON
 * ============================================================
 */

$exportacion = [

    "format" => "RolForge-JSON",

    /*
     * Se mantiene 1.1 porque ahora los objetos exportados
     * incluyen description.
     */
    "version" => "1.1",

    "target" => "foundry-vtt",

    "character" => $character,

    "entities" => $datos["entities"],

    "choices" => $datos["choices"],

    "skills" => $datos["skills"],

    "proficiencies" => $datos["proficiencies"],

    "spells" => $datos["spells"],

    "items" => $datos["items"],

    "additional_data" => $additionalData
];


/*
 * ============================================================
 * 9. GENERAR JSON
 * ============================================================
 */

$json = json_encode(
    $exportacion,
    JSON_PRETTY_PRINT |
    JSON_UNESCAPED_UNICODE |
    JSON_UNESCAPED_SLASHES
);

if ($json === false) {

    http_response_code(500);

    die(
        "No se pudo generar el JSON: " .
        json_last_error_msg()
    );
}


/*
 * ============================================================
 * 10. NOMBRE DEL ARCHIVO
 * ============================================================
 */

$nombrePersonaje = preg_replace(
    '/[^a-zA-Z0-9_-]/',
    '_',
    $personaje["name"] ?? "personaje"
);

$nombreArchivo =
    "personaje_" .
    $nombrePersonaje .
    ".json";


/*
 * ============================================================
 * 11. DESCARGAR
 * ============================================================
 */

header(
    "Content-Type: application/json; charset=UTF-8"
);

header(
    'Content-Disposition: attachment; filename="' .
    $nombreArchivo .
    '"'
);

header(
    "Content-Length: " .
    strlen($json)
);

echo $json;

exit;