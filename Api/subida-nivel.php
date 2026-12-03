<?php

require_once __DIR__ . "/ficha-personaje.php";
require_once __DIR__ . "/modelo-persistencia.php";

function cargarPersonajeSubida(PDO $conexion, int $usuarioId, int $id, bool $bloquear = false): array {
    $sql = "SELECT * FROM characters WHERE id = ? AND user_id = ?";
    if ($bloquear && $conexion->getAttribute(PDO::ATTR_DRIVER_NAME) === "mysql") {
        $sql .= " FOR UPDATE";
    }
    $consulta = $conexion->prepare($sql);
    $consulta->execute([$id, $usuarioId]);
    $personaje = $consulta->fetch(PDO::FETCH_ASSOC);
    if (!$personaje) {
        throw new InvalidArgumentException("Personaje no encontrado.");
    }
    $consulta = $conexion->prepare("SELECT entity_type, entity_name, source, source_id FROM character_entities WHERE character_id = ? ORDER BY id");
    $consulta->execute([$id]);
    $entidades = $consulta->fetchAll(PDO::FETCH_ASSOC);
    $identidad = [];
    foreach ($entidades as $entidad) {
        if (in_array($entidad["entity_type"], ["class", "subclass"], true)) {
            $identidad[$entidad["entity_type"]][] = $entidad;
        }
    }
    if (count($identidad["class"] ?? []) !== 1 || count($identidad["subclass"] ?? []) > 1) {
        throw new InvalidArgumentException("La subida requiere una única clase y como máximo una subclase.");
    }
    $claseEntidad = $identidad["class"][0];
    $refClase = ["tipo" => "class", "name" => $claseEntidad["entity_name"], "source" => $claseEntidad["source"]];
    $datosClase = datosArchivoClase($refClase);
    $clase = cargarClaseConstruccion($refClase);
    $subclase = null;
    if (!empty($identidad["subclass"])) {
        $entidad = $identidad["subclass"][0];
        $subclase = referenciaSubclase5e([
            "name" => $entidad["entity_name"], "source" => $entidad["source"],
            "className" => $clase["name"], "classSource" => $clase["source"],
            "shortName" => explode("|", $entidad["source_id"])[4] ?? ""
        ]);
    }
    return ["personaje" => $personaje, "entidades" => $entidades, "clase" => $clase, "datosClase" => $datosClase, "subclase" => $subclase];
}

function analizarSubida(array $contexto): array {
    $clase = $contexto["clase"];
    $nivel = (int)$contexto["personaje"]["level"];
    $maximo = nivelMaximoClase5e($clase);
    if ($nivel < 1 || $nivel >= $maximo) {
        throw new InvalidArgumentException("El personaje ya ha alcanzado el nivel máximo disponible para su clase.");
    }
    $caras = $clase["hd"]["faces"] ?? null;
    if (!is_int($caras) || $caras < 2 || ($clase["hd"]["number"] ?? null) !== 1) {
        throw new RuntimeException("El dado de golpe de esta clase no está soportado.");
    }
    $siguiente = $nivel + 1;
    $resultado = entidadesRasgosNuevoNivel($contexto["datosClase"], $clase, $contexto["subclase"], $nivel);
    $rasgos = [];
    $pendientes = [];
    $asi = false;
    $limiteASI = null;
    foreach ($resultado["entidades"] as $entidad) {
        $datos = rasgoFicha($contexto["datosClase"], $entidad);
        if ($datos === null) {
            $pendientes[] = "No se puede interpretar el rasgo " . $entidad["entity_name"] . ".";
            continue;
        }
        $rasgos[] = ["entidad" => $entidad, "datos" => $datos];
        if (!empty($datos["_copy"]) || !isset($datos["entries"]) || !is_array($datos["entries"])) {
            $pendientes[] = "No se pueden interpretar los efectos del rasgo " . $datos["name"] . ".";
            continue;
        }
        if (!empty($datos["isClassFeatureVariant"])) {
            $pendientes[] = "Rasgo de clase opcional no implementado: " . $datos["name"] . ".";
        }
        $textos = [];
        $entradas = $datos["entries"] ?? [];
        array_walk_recursive($entradas, function ($valor) use (&$textos) {
            if (is_string($valor)) $textos[] = $valor;
        });
        $esASI = strcasecmp($datos["name"], "Ability Score Improvement") === 0;
        if ($esASI) {
            if ($asi) $pendientes[] = "Hay varias mejoras de características en este nivel.";
            $asi = true;
            $texto = implode(" ", $textos);
            if (preg_match('/above (\d+)/i', $texto, $coincidencia)) {
                $limiteASI = (int)$coincidencia[1];
            } elseif (preg_match('/\{@feat Ability Score Improvement(?:\|([^}|]+))?/i', $texto, $coincidencia)) {
                $doteASI = buscarDote5e(cargarDotes5e(), "Ability Score Improvement", $coincidencia[1] ?? $datos["source"]);
                if ($doteASI === null) {
                    $pendientes[] = "No se encontró la regla de mejora de características.";
                } else {
                    foreach (variantesAtributosDote($doteASI) as $variante) {
                        $limiteASI = $variante["maximo"];
                    }
                }
            }
        } elseif (preg_match('/\b(choose|choice|select|chosen|replace|learn|learns|pick)\b|\b(?:one|two|three) of the following\b|\{@(?:optionalfeature|feat|reward|charoption)\b/i', implode(" ", $textos))) {
            $pendientes[] = "Revisar la elección del rasgo " . $datos["name"] . ".";
        }
        $inspeccionar = function ($nodo) use (&$inspeccionar): bool {
            if (!is_array($nodo)) return false;
            if (($nodo["type"] ?? "") === "options" || isset($nodo["choose"])) return true;
            foreach ($nodo as $valor) {
                if (is_array($valor) && $inspeccionar($valor)) return true;
            }
            return false;
        };
        if (!$esASI && $inspeccionar($datos["entries"] ?? [])) $pendientes[] = "Opciones no implementadas del rasgo " . $datos["name"] . ".";
        foreach ($datos as $campo => $valor) {
            if ($valor && (preg_match('/Proficiencies$/', $campo) || in_array($campo, ["additionalSpells", "optionalfeatureProgression", "featProgression"], true))) {
                $pendientes[] = "Regla del rasgo todavía no implementada: " . $datos["name"] . " (" . $campo . ").";
            }
        }
    }
    foreach ($clase["classFeatures"] ?? [] as $entrada) {
        if (!is_array($entrada) || empty($entrada["gainSubclassFeature"]) || $contexto["subclase"] !== null) continue;
        $partes = explode("|", $entrada["classFeature"] ?? "");
        if (isset($partes[3]) && ctype_digit($partes[3]) && (int)$partes[3] <= $siguiente) {
            $pendientes[] = "Seleccionar subclase: esta decisión todavía no está disponible en la subida.";
            break;
        }
    }
    $origenes = [$clase];
    if ($contexto["subclase"] !== null) {
        foreach ($contexto["datosClase"]["subclass"] ?? [] as $subclase) {
            $identidad = $contexto["subclase"];
            if (($subclase["name"] ?? "") === $identidad["name"] && ($subclase["source"] ?? "") === $identidad["source"] &&
                ($subclase["shortName"] ?? "") === $identidad["shortName"] && ($subclase["className"] ?? "") === $identidad["className"] &&
                ($subclase["classSource"] ?? "") === $identidad["classSource"]) {
                $origenes[] = $subclase;
                break;
            }
        }
    }
    foreach ($origenes as $origen) {
        if (!empty($origen["_copy"])) $pendientes[] = "La progresión heredada de " . $origen["name"] . " no está implementada.";
        if (!empty($origen["additionalSpells"])) $pendientes[] = "Los conjuros adicionales de " . $origen["name"] . " no están implementados.";
        foreach (["cantripProgression", "spellsKnownProgression", "preparedSpellsProgression"] as $campo) {
            $progresion = $origen[$campo] ?? null;
            if (is_array($progresion) && ($progresion[$nivel] ?? 0) > ($progresion[$nivel - 1] ?? 0)) {
                $pendientes[] = "Progresión de conjuros no implementada: " . $campo . ".";
            }
        }
        $dotesAnteriores = array_filter($contexto["entidades"], function ($entidad) { return $entidad["entity_type"] === "feat"; });
        if ($dotesAnteriores) {
            $catalogo = cargarDotes5e();
            foreach ($dotesAnteriores as $entidad) {
                $dote = buscarDote5e($catalogo, $entidad["entity_name"], $entidad["source"]);
                if ($dote === null) {
                    $pendientes[] = "No se encontró la dote anterior " . $entidad["entity_name"] . ".";
                    continue;
                }
                $entradas = $dote["entries"] ?? [];
                $textos = [];
                array_walk_recursive($entradas, function ($valor) use (&$textos) {
                    if (is_string($valor)) $textos[] = $valor;
                });
                if (preg_match('/\b(?:whenever|each time|when) you gain a level\b/i', implode(" ", $textos))) {
                    $pendientes[] = "El efecto por nivel de la dote " . $dote["name"] . " no está implementado.";
                }
            }
        }
        foreach (["spellsKnownProgressionFixed", "spellsKnownProgressionFixedByLevel"] as $campo) {
            $progresion = $origen[$campo] ?? null;
            $valor = $campo === "spellsKnownProgressionFixed" ? ($progresion[$nivel] ?? null) : ($progresion[(string)$siguiente] ?? null);
            if (!empty($valor)) $pendientes[] = "Progresión de conjuros no implementada: " . $campo . ".";
        }
        foreach (["optionalfeatureProgression", "featProgression"] as $campo) {
            foreach ($origen[$campo] ?? [] as $progresion) {
                $valores = $progresion["progression"] ?? [];
                $aumento = array_is_list($valores)
                    ? (($valores[$nivel] ?? 0) > ($valores[$nivel - 1] ?? 0))
                    : !empty($valores[(string)$siguiente]);
                if ($aumento) $pendientes[] = "Elección no implementada: " . ($progresion["name"] ?? $campo) . ".";
            }
        }
        if (!empty($origen["casterProgression"])) {
            $pendientes[] = "La actualización de espacios y progresiones de magia todavía no está implementada.";
        }
        foreach (["itemMasteriesProgression"] as $campo) {
            $valores = $origen[$campo] ?? [];
            if (is_array($valores) && isset($valores[(string)$siguiente])) {
                $pendientes[] = "Elección no implementada: " . $campo . ".";
            }
        }
    }
    foreach ($resultado["advertencias"] as $advertencia) {
        $pendientes[] = "Rasgo no interpretado: " . ($advertencia["source_id"] ?? $advertencia["decision"]);
    }
    return ["nivel" => $siguiente, "caras" => $caras, "asi" => $asi, "limiteASI" => $limiteASI, "rasgos" => $rasgos, "pendientes" => array_values(array_unique($pendientes))];
}

function validarSubida(array $contexto, array $avance, array $elecciones): array {
    if ($avance["pendientes"]) throw new InvalidArgumentException("Hay decisiones de nivel todavía no implementadas.");
    $pg = $elecciones["pg"] ?? null;
    if (!is_int($pg) || $pg < 1 || $pg > $avance["caras"]) throw new InvalidArgumentException("Los puntos de golpe no son válidos.");
    $incrementos = array_fill_keys(["str", "dex", "con", "int", "wis", "cha"], 0);
    $dote = null;
    $doteAtributos = null;
    if ($avance["asi"]) {
        $modo = $elecciones["modo"] ?? "";
        if ($modo === "dote") {
            $clave = $elecciones["dote"] ?? "";
            $catalogo = cargarDotes5e();
            $dote = is_string($clave) ? ($catalogo[strtolower($clave)] ?? null) : null;
            if ($dote === null) throw new InvalidArgumentException("Selecciona una dote válida.");
            if (!empty($dote["_copy"]) || variantesDote5e($dote)) throw new InvalidArgumentException("Las decisiones de esta dote todavía no están implementadas.");
            foreach ($contexto["entidades"] as $entidad) {
                if ($entidad["entity_type"] === "feat" && strcasecmp($entidad["source_id"], $clave) === 0 && !empty($dote["ability"])) {
                    throw new InvalidArgumentException("Todavía no se pueden distinguir las mejoras de una dote repetida.");
                }
            }
            foreach ($dote as $campo => $valor) {
                if ($valor && (preg_match('/Proficiencies$/', $campo) || in_array($campo, ["additionalSpells", "feats", "resist", "immune", "vulnerable", "conditionImmune"], true))) {
                    throw new InvalidArgumentException("Las concesiones de esta dote todavía no están implementadas: " . $campo . ".");
                }
            }
            if (isset($elecciones["dote_atributos"]) && !is_array($elecciones["dote_atributos"])) throw new InvalidArgumentException("La mejora de la dote no es válida.");
            $datos = ["fijos" => $incrementos, "variantes" => [], "limite" => null,
                "atributosBase" => [
                    "fuerza" => (int)$contexto["personaje"]["strength"], "destreza" => (int)$contexto["personaje"]["dexterity"],
                    "constitucion" => (int)$contexto["personaje"]["constitution"], "inteligencia" => (int)$contexto["personaje"]["intelligence"],
                    "sabiduria" => (int)$contexto["personaje"]["wisdom"], "carisma" => (int)$contexto["personaje"]["charisma"]
                ], "cantidadDotes" => 1, "dotes" => [$clave => $dote]];
            $validacion = validarEleccionesRaza($datos, ["dotes_raza" => [$clave], "dotes_atributos" => [$elecciones["dote_atributos"] ?? []]]);
            if ($validacion["errores"]) throw new InvalidArgumentException(implode(" ", $validacion["errores"]));
            $doteAtributos = $validacion["elecciones_dotes"][0];
            foreach ($doteAtributos["bonificadores"] ?? [] as $atributo => $cantidad) $incrementos[$atributo] = $cantidad;
            $textos = [];
            $entradas = $dote["entries"] ?? [];
            array_walk_recursive($entradas, function ($valor) use (&$textos) {
                if (is_string($valor)) $textos[] = $valor;
            });
            if (preg_match('/\b(choose|choice|select|chosen)\b|hit point maximum|max(?:imum)? hit points/i', implode(" ", $textos))) {
                throw new InvalidArgumentException("Los efectos o decisiones adicionales de esta dote todavía no están implementados.");
            }
        } elseif (in_array($modo, ["dos", "uno"], true)) {
            $valores = $elecciones["atributos"] ?? null;
            if (!is_array($valores) || array_diff(array_keys($valores), array_keys($incrementos))) throw new InvalidArgumentException("Las mejoras no son válidas.");
            foreach ($incrementos as $clave => $_) {
                $valor = $valores[$clave] ?? null;
                if (!is_int($valor) || $valor < 0 || $valor > ($modo === "uno" ? 1 : 2)) throw new InvalidArgumentException("Las mejoras no son válidas.");
                $incrementos[$clave] = $valor;
            }
            if (array_sum($incrementos) !== 2) throw new InvalidArgumentException("Debes asignar exactamente dos puntos.");
            foreach (["str" => "strength", "dex" => "dexterity", "con" => "constitution", "int" => "intelligence", "wis" => "wisdom", "cha" => "charisma"] as $clave => $campo) {
                if ($incrementos[$clave] > 0 && $avance["limiteASI"] !== null && (int)$contexto["personaje"][$campo] + $incrementos[$clave] > $avance["limiteASI"]) {
                    throw new InvalidArgumentException("La mejora no puede superar " . $avance["limiteASI"] . ".");
                }
            }
        } else {
            throw new InvalidArgumentException("Selecciona una mejora de características o una dote.");
        }
    }
    foreach (["str" => "strength", "dex" => "dexterity", "con" => "constitution", "int" => "intelligence", "wis" => "wisdom", "cha" => "charisma"] as $clave => $campo) {
        if ((int)$contexto["personaje"][$campo] + $incrementos[$clave] > 255) throw new InvalidArgumentException("Una característica supera el máximo almacenado.");
    }
    return ["pg" => $pg, "incrementos" => $incrementos, "dote" => $dote, "doteAtributos" => $doteAtributos];
}

function guardarSubida(PDO $conexion, int $usuarioId, int $id, array $original, array $elecciones): void {
    $conexion->beginTransaction();
    try {
        $contexto = cargarPersonajeSubida($conexion, $usuarioId, $id, true);
        if ($contexto["personaje"] !== $original["personaje"] || $contexto["entidades"] !== $original["entidades"]) {
            throw new RuntimeException("El personaje ha cambiado. Cancela y empieza de nuevo.");
        }
        $avance = analizarSubida($contexto);
        $resuelto = validarSubida($contexto, $avance, $elecciones);
        $a = $resuelto["incrementos"];
        $personaje = $contexto["personaje"];
        $consulta = $conexion->prepare("UPDATE characters SET level = ?, hp = hp + ?, max_hp = max_hp + ?, strength = strength + ?, dexterity = dexterity + ?, constitution = constitution + ?, intelligence = intelligence + ?, wisdom = wisdom + ?, charisma = charisma + ? WHERE id = ? AND user_id = ? AND level = ?");
        $consulta->execute([$avance["nivel"], $resuelto["pg"], $resuelto["pg"], $a["str"], $a["dex"], $a["con"], $a["int"], $a["wis"], $a["cha"], $id, $usuarioId, (int)$personaje["level"]]);
        if ($consulta->rowCount() !== 1) throw new RuntimeException("No se pudo actualizar el personaje.");
        $datosHabilidades = json_decode(file_get_contents(__DIR__ . "/../data/5etools/skills.json"), true);
        if (!isset($datosHabilidades["skill"]) || !is_array($datosHabilidades["skill"])) throw new RuntimeException("No se pudieron leer las habilidades.");
        $mapaAtributos = ["str" => "strength", "dex" => "dexterity", "con" => "constitution", "int" => "intelligence", "wis" => "wisdom", "cha" => "charisma"];
        $modificadores = [];
        foreach ($mapaAtributos as $clave => $campo) {
            $base = (int)$personaje[$campo];
            $modificadores[$clave] = (int)floor(($base + $a[$clave] - 10) / 2) - (int)floor(($base - 10) / 2);
        }
        $competenciaAnterior = 2 + intdiv(max(0, (int)$personaje["level"] - 1), 4);
        $competenciaNueva = 2 + intdiv(max(0, $avance["nivel"] - 1), 4);
        $consulta = $conexion->prepare("UPDATE character_skills SET bonus = bonus + ? + CASE WHEN expertise = 1 THEN ? WHEN proficient = 1 THEN ? ELSE 0 END WHERE character_id = ? AND LOWER(skill) = ?");
        foreach ($datosHabilidades["skill"] as $habilidad) {
            $atributo = $habilidad["ability"] ?? "";
            if (($habilidad["source"] ?? "") !== "PHB" || !isset($modificadores[$atributo], $habilidad["name"])) continue;
            $diferencia = $competenciaNueva - $competenciaAnterior;
            $consulta->execute([$modificadores[$atributo], 2 * $diferencia, $diferencia, $id, strtolower($habilidad["name"])]);
        }
        $insertarEntidad = $conexion->prepare("INSERT INTO character_entities (character_id, entity_type, entity_name, source, source_id) VALUES (?, ?, ?, ?, ?)");
        $existentes = array_fill_keys(array_column($contexto["entidades"], "source_id"), true);
        foreach ($avance["rasgos"] as $rasgo) {
            $entidad = $rasgo["entidad"];
            if (!isset($existentes[$entidad["source_id"]])) {
                $insertarEntidad->execute([$id, $entidad["entity_type"], $entidad["entity_name"], $entidad["source"], $entidad["source_id"]]);
            }
        }
        $filas = [];
        $origen = $contexto["clase"]["name"] . "|" . $contexto["clase"]["source"];
        $registro = ["pg" => $resuelto["pg"], "media" => $elecciones["media"] ?? false, "atributos" => $a];
        if ($avance["asi"]) $registro["modo"] = $elecciones["modo"];
        if ($resuelto["dote"] !== null) $registro["dote"] = referencia5e("feat", $resuelto["dote"]["name"] . "|" . $resuelto["dote"]["source"]);
        anadirEleccionesPersistibles($filas, "class", $origen, $registro, "nivel." . $avance["nivel"]);
        if ($resuelto["dote"] !== null) {
            $dote = $resuelto["dote"];
            $idDote = $dote["name"] . "|" . $dote["source"];
            $insertarEntidad->execute([$id, "feat", $dote["name"], $dote["source"], $idDote]);
            if ($resuelto["doteAtributos"] !== null) {
                $datosDote = $resuelto["doteAtributos"];
                unset($datosDote["bonificadores"]);
                anadirEleccionesPersistibles($filas, "feat", $idDote, $datosDote, "atributos");
            }
        }
        $insertarEleccion = $conexion->prepare("INSERT INTO character_choices (character_id, source_type, source_id, choice_key, value, value_source, value_source_id) VALUES (?, ?, ?, ?, ?, ?, ?)");
        foreach ($filas as $fila) $insertarEleccion->execute([$id, $fila["source_type"], $fila["source_id"], $fila["choice_key"], $fila["value"], $fila["value_source"], $fila["value_source_id"]]);
        $conexion->commit();
    } catch (Throwable $error) {
        if ($conexion->inTransaction()) $conexion->rollBack();
        throw $error;
    }
}
