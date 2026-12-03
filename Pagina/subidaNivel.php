<?php

require_once __DIR__ . "/../Api/autenticacion.php";
exigirUsuario();
require_once __DIR__ . "/../Api/conexion.php";
require_once __DIR__ . "/../Api/subida-nivel.php";
require_once __DIR__ . "/selector-ficha.php";

$id = filter_input(INPUT_GET, "id", FILTER_VALIDATE_INT, ["options" => ["min_range" => 1]]);
if (!$id) {
    http_response_code(404);
    die("Personaje no encontrado.");
}
$usuarioId = (int)$_SESSION["usuario_id"];
try {
    $contexto = cargarPersonajeSubida($conexion, $usuarioId, $id);
    $avance = analizarSubida($contexto);
} catch (InvalidArgumentException $error) {
    http_response_code(409);
    die(htmlspecialchars($error->getMessage(), ENT_QUOTES, "UTF-8"));
} catch (RuntimeException $error) {
    error_log("Error al preparar la subida de nivel: " . $error->getMessage());
    http_response_code(500);
    die("No se pudieron consultar los avances de clase.");
}

if (!isset($_SESSION["subidas_nivel"][$id])) {
    $_SESSION["subidas_nivel"][$id] = [
        "token" => bin2hex(random_bytes(32)), "etapa" => "pg",
        "original" => ["personaje" => $contexto["personaje"], "entidades" => $contexto["entidades"]],
        "elecciones" => []
    ];
}
$estado = &$_SESSION["subidas_nivel"][$id];
$error = "";
$nombres = ["str" => "Fuerza", "dex" => "Destreza", "con" => "Constitución", "int" => "Inteligencia", "wis" => "Sabiduría", "cha" => "Carisma"];
$campos = ["str" => "strength", "dex" => "dexterity", "con" => "constitution", "int" => "intelligence", "wis" => "wisdom", "cha" => "charisma"];

if ($estado["original"]["personaje"] !== $contexto["personaje"] || $estado["original"]["entidades"] !== $contexto["entidades"]) {
    $error = "El personaje ha cambiado. Cancela la subida y vuelve a empezarla.";
}

function etapasSubida(array $avance, array $elecciones): array {
    $etapas = ["pg", "rasgos"];
    if ($avance["asi"]) {
        $etapas[] = "modo";
        $etapas[] = ($elecciones["modo"] ?? "") === "dote" ? "dote" : "atributos";
        if (($elecciones["modo"] ?? "") === "dote" && !empty($elecciones["dote"])) {
            $catalogo = cargarDotes5e();
            $dote = $catalogo[strtolower($elecciones["dote"])] ?? null;
            if ($dote && variantesAtributosDote($dote)) $etapas[] = "atributos_dote";
        }
    }
    $etapas[] = "resumen";
    return $etapas;
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    if (!is_string($_POST["token"] ?? null) || !hash_equals($estado["token"], $_POST["token"])) {
        http_response_code(403);
        die("La solicitud no es válida.");
    }
    $accion = $_POST["accion"] ?? "";
    if ($accion === "cancelar") {
        unset($_SESSION["subidas_nivel"][$id]);
        header("Location: personaje.php?id=" . $id);
        exit;
    }
    try {
        if ($error !== "") throw new InvalidArgumentException($error);
        $etapas = etapasSubida($avance, $estado["elecciones"]);
        $posicion = array_search($estado["etapa"], $etapas, true);
        if ($posicion === false) throw new InvalidArgumentException("La etapa de subida no es válida.");
        if ($accion === "volver") {
            if ($posicion === 0) throw new InvalidArgumentException("La etapa de subida no es válida.");
            $estado["etapa"] = $etapas[$posicion - 1];
        } elseif ($accion === "siguiente") {
            $elecciones = $estado["elecciones"];
            if ($estado["etapa"] === "pg") {
                $media = isset($_POST["media"]);
                $pg = $media ? intdiv($avance["caras"], 2) + 1 : filter_var($_POST["pg"] ?? null, FILTER_VALIDATE_INT);
                if ($pg === false || $pg < 1 || $pg > $avance["caras"]) throw new InvalidArgumentException("Indica un resultado entre 1 y " . $avance["caras"] . ".");
                $elecciones["pg"] = $pg;
                $elecciones["media"] = $media;
            } elseif ($estado["etapa"] === "rasgos") {
                if ($avance["pendientes"]) throw new InvalidArgumentException("Esta subida contiene decisiones que todavía no se pueden resolver.");
            } elseif ($estado["etapa"] === "modo") {
                $modo = $_POST["modo"] ?? "";
                if (!in_array($modo, ["dote", "dos", "uno"], true)) throw new InvalidArgumentException("Selecciona una opción.");
                if (($elecciones["modo"] ?? null) !== $modo) unset($elecciones["atributos"], $elecciones["dote"], $elecciones["dote_atributos"]);
                $elecciones["modo"] = $modo;
            } elseif ($estado["etapa"] === "atributos") {
                $atributos = [];
                if (!is_array($_POST["atributos"] ?? null)) throw new InvalidArgumentException("Selecciona una distribución válida.");
                foreach ($nombres as $clave => $nombre) {
                    $valor = filter_var($_POST["atributos"][$clave] ?? null, FILTER_VALIDATE_INT);
                    if ($valor === false) throw new InvalidArgumentException("Selecciona una distribución válida.");
                    $atributos[$clave] = $valor;
                }
                $elecciones["atributos"] = $atributos;
                validarSubida($contexto, $avance, $elecciones);
            } elseif ($estado["etapa"] === "dote") {
                $clave = $_POST["dote"] ?? "";
                $catalogo = cargarDotes5e();
                if (!is_string($clave) || !isset($catalogo[strtolower($clave)])) throw new InvalidArgumentException("Selecciona una dote válida.");
                if (($elecciones["dote"] ?? null) !== $clave) unset($elecciones["dote_atributos"]);
                $elecciones["dote"] = $clave;
                if (!variantesAtributosDote($catalogo[strtolower($clave)])) validarSubida($contexto, $avance, $elecciones);
            } elseif ($estado["etapa"] === "atributos_dote") {
                $elecciones["dote_atributos"] = $_POST["dote_atributos"] ?? [];
                validarSubida($contexto, $avance, $elecciones);
            } else {
                throw new InvalidArgumentException("La etapa de subida no es válida.");
            }
            $estado["elecciones"] = $elecciones;
            $etapas = etapasSubida($avance, $elecciones);
            $posicion = array_search($estado["etapa"], $etapas, true);
            $estado["etapa"] = $etapas[$posicion + 1];
        } elseif ($accion === "confirmar" && $estado["etapa"] === "resumen") {
            guardarSubida($conexion, $usuarioId, (int)$id, $estado["original"], $estado["elecciones"]);
            unset($_SESSION["subidas_nivel"][$id]);
            header("Location: personaje.php?id=" . $id);
            exit;
        } else {
            throw new InvalidArgumentException("La acción de subida no es válida.");
        }
        header("Location: subidaNivel.php?id=" . $id);
        exit;
    } catch (InvalidArgumentException $excepcion) {
        $error = $excepcion->getMessage();
    } catch (PDOException $excepcion) {
        error_log("Error de base de datos al guardar la subida: " . $excepcion->getMessage());
        $error = "No se pudo guardar la subida de nivel. Inténtalo de nuevo.";
    } catch (RuntimeException $excepcion) {
        error_log("Error al guardar la subida: " . $excepcion->getMessage());
        $error = $excepcion->getMessage();
    }
}

$elecciones = $estado["elecciones"];
$etapa = $estado["etapa"];
$esc = function ($valor) { return htmlspecialchars((string)$valor, ENT_QUOTES, "UTF-8"); };
$doteElegida = null;
if (!empty($elecciones["dote"])) {
    $catalogo = cargarDotes5e();
    $doteElegida = $catalogo[strtolower($elecciones["dote"])] ?? null;
}
$opcionesDotes = [];
if ($etapa === "dote") {
    foreach (cargarDotes5e() as $dote) {
        $opcionesDotes[$dote["name"] . "|" . $dote["source"]] = [
            "name" => $dote["name"], "source" => $dote["source"],
            "descripcion" => primerTexto($dote["entries"] ?? []), "detalles" => []
        ];
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Subir de nivel - RolForge</title>
    <link rel="stylesheet" href="../Api/global.css">
</head>
<body>
<main class="crear-personaje">
    <header class="cabecera">
        <div class="logo">⚔ ROLFORGE ⚔</div>
        <div class="usuario">👤 <?= $esc($_SESSION["usuario"]) ?></div>
    </header>
    <div class="formulario-personaje ficha-personaje">
        <h1>Subir de nivel</h1>
        <p><?= $esc($contexto["personaje"]["name"]) ?> · Nivel <?= (int)$contexto["personaje"]["level"] ?> → Nivel <?= $avance["nivel"] ?></p>
        <?php if ($error !== ""): ?><p role="alert"><?= $esc($error) ?></p><?php endif; ?>
        <form method="post" id="form-subida">
            <input type="hidden" name="token" value="<?= $esc($estado["token"]) ?>">
            <section class="seccion-creacion">
            <?php if ($etapa === "pg"): ?>
                <h2>Puntos de golpe</h2>
                <label><input id="usar-media" type="checkbox" name="media" value="1" <?= ($elecciones["media"] ?? true) ? "checked" : "" ?>> Usar media del dado de golpe (<?= intdiv($avance["caras"], 2) + 1 ?>)</label>
                <div id="pg-manual"><label for="pg">Resultado del d<?= $avance["caras"] ?></label>
                    <input type="number" id="pg" name="pg" min="1" max="<?= $avance["caras"] ?>" value="<?= $esc($elecciones["pg"] ?? "") ?>"></div>
            <?php elseif ($etapa === "rasgos"): ?>
                <h2>Características del nuevo nivel</h2>
                <p>Revisa los rasgos: la interpretación automática de decisiones todavía es limitada.</p>
                <?php if (!$avance["rasgos"]): ?><p>Sin rasgos nuevos en los datos locales.</p><?php endif; ?>
                <?php foreach ($avance["rasgos"] as $rasgo): ?>
                    <details class="ficha-elemento"><summary><?= $esc($rasgo["entidad"]["entity_name"]) ?></summary><?= renderizarEntradaDote5e($rasgo["datos"]["entries"] ?? []) ?></details>
                <?php endforeach; ?>
                <?php if ($avance["pendientes"]): ?>
                    <p role="alert">No se puede confirmar esta subida: hay decisiones o progresiones todavía no implementadas.</p>
                    <ul><?php foreach ($avance["pendientes"] as $pendiente): ?><li><?= $esc($pendiente) ?></li><?php endforeach; ?></ul>
                <?php endif; ?>
            <?php elseif ($etapa === "modo"): ?>
                <h2>Mejora de características o dote</h2>
                <?php foreach (["dote" => "Dote", "dos" => "+2 a una característica", "uno" => "+1 a dos características"] as $valor => $titulo): ?>
                    <p><label><input type="radio" name="modo" value="<?= $valor ?>" required <?= ($elecciones["modo"] ?? "") === $valor ? "checked" : "" ?>> <?= $esc($titulo) ?></label></p>
                <?php endforeach; ?>
            <?php elseif ($etapa === "atributos"): ?>
                <h2>Mejora de características</h2>
                <p>Puntos por asignar: <strong id="puntos-restantes">2</strong></p>
                <div id="atributos-puntos" data-maximo="<?= ($elecciones["modo"] ?? "") === "uno" ? 1 : 2 ?>">
                    <?php foreach ($nombres as $clave => $nombre): ?>
                        <div class="atributo" data-atributo data-base="<?= (int)$contexto["personaje"][$campos[$clave]] ?>" data-limite="<?= (int)($avance["limiteASI"] ?? 255) ?>">
                            <span><?= $esc($nombre) ?></span>
                            <button type="button" data-cambiar="-1" aria-label="Quitar punto de <?= $esc($nombre) ?>">−</button>
                            <span data-valor></span>
                            <button type="button" data-cambiar="1" aria-label="Añadir punto a <?= $esc($nombre) ?>">+</button>
                            <input type="hidden" name="atributos[<?= $clave ?>]" value="<?= (int)($elecciones["atributos"][$clave] ?? 0) ?>">
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php elseif ($etapa === "dote"): ?>
                <h2>Elegir dote</h2>
                <?php mostrarSelectorFicha("dote", "dote", $opcionesDotes, $elecciones["dote"] ?? "", "dote"); ?>
            <?php elseif ($etapa === "atributos_dote" && $doteElegida !== null): ?>
                <h2>Mejora de características de <?= $esc($doteElegida["name"]) ?></h2>
                <?php $variantes = variantesAtributosDote($doteElegida); $indice = (int)($elecciones["dote_atributos"]["reparto"] ?? 0); ?>
                <label for="reparto">Reparto</label>
                <select id="reparto" name="dote_atributos[reparto]">
                    <?php foreach ($variantes as $i => $variante): ?><option value="<?= $i ?>" <?= $indice === $i ? "selected" : "" ?>><?= $esc(implode(" / ", array_map(function ($v) { return "+" . $v; }, array_merge(array_values($variante["fijos"]), $variante["incrementos"])))) ?></option><?php endforeach; ?>
                </select>
                <div id="atributos-dote" data-variantes="<?= $esc(json_encode($variantes, JSON_THROW_ON_ERROR)) ?>" data-nombres="<?= $esc(json_encode($nombres, JSON_THROW_ON_ERROR)) ?>" data-seleccion="<?= $esc(json_encode($elecciones["dote_atributos"]["atributos"] ?? [], JSON_THROW_ON_ERROR)) ?>"></div>
            <?php elseif ($etapa === "resumen"): ?>
                <h2>Resumen</h2>
                <p>Puntos de golpe: +<?= (int)$elecciones["pg"] ?></p>
                <h3>Nuevos rasgos</h3>
                <ul><?php foreach ($avance["rasgos"] as $rasgo): ?><li><?= $esc($rasgo["entidad"]["entity_name"]) ?></li><?php endforeach; ?></ul>
                <?php if ($avance["asi"]): ?>
                    <?php if ($doteElegida): ?><p>Dote: <?= $esc($doteElegida["name"]) ?> (<?= $esc($doteElegida["source"]) ?>)</p>
                    <?php $resumenDote = validarSubida($contexto, $avance, $elecciones); ?>
                    <?php foreach ($resumenDote["incrementos"] as $clave => $valor): ?><?php if ($valor): ?><p><?= $esc($nombres[$clave]) ?> +<?= (int)$valor ?></p><?php endif; ?><?php endforeach; ?>
                    <?php else: ?><p>Mejoras: <?php foreach ($elecciones["atributos"] as $clave => $valor): ?><?= $valor ? $esc($nombres[$clave]) . " +" . (int)$valor . " " : "" ?><?php endforeach; ?></p><?php endif; ?>
                <?php endif; ?>
            <?php endif; ?>
            </section>
            <div class="acciones-creacion acciones-subida">
                <button type="submit" name="accion" value="<?= $etapa === "pg" ? "cancelar" : "volver" ?>" formnovalidate><?= $etapa === "pg" ? "Cancelar subida de nivel" : "Volver" ?></button>
                <button type="submit" name="accion" value="<?= $etapa === "resumen" ? "confirmar" : "siguiente" ?>" id="siguiente" <?= $etapa === "rasgos" && $avance["pendientes"] ? "disabled" : "" ?>><?= $etapa === "resumen" ? "Confirmar subida de nivel" : "Siguiente" ?></button>
            </div>
            <?php if ($etapa !== "pg"): ?><p><button type="submit" name="accion" value="cancelar" formnovalidate>Cancelar subida de nivel</button></p><?php endif; ?>
        </form>
    </div>
</main>
<script src="../Api/selector-ficha.js"></script>
<script src="../Api/subida-nivel.js"></script>
</body>
</html>
