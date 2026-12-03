<?php

require_once __DIR__ . "/../Api/subida-nivel.php";

function comprobarSubida(bool $condicion, string $mensaje): void {
    if (!$condicion) throw new RuntimeException($mensaje);
}
function rechazarSubida(callable $accion, string $mensaje): void {
    try {
        $accion();
    } catch (InvalidArgumentException | RuntimeException $error) {
        return;
    }
    throw new RuntimeException($mensaje);
}

$db = new PDO("sqlite::memory:", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE characters (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, name TEXT NOT NULL, level INTEGER NOT NULL, experience INTEGER NOT NULL, strength INTEGER NOT NULL, dexterity INTEGER NOT NULL, constitution INTEGER NOT NULL, intelligence INTEGER NOT NULL, wisdom INTEGER NOT NULL, charisma INTEGER NOT NULL, hp INTEGER NOT NULL, max_hp INTEGER NOT NULL, temporary_hp INTEGER NOT NULL, armor_class INTEGER NOT NULL)");
$db->exec("CREATE TABLE character_entities (id INTEGER PRIMARY KEY, character_id INTEGER NOT NULL, entity_type TEXT NOT NULL, entity_name TEXT NOT NULL, source TEXT NOT NULL, source_id TEXT NOT NULL)");
$db->exec("CREATE TABLE character_choices (id INTEGER PRIMARY KEY, character_id INTEGER NOT NULL, source_type TEXT NOT NULL, source_id TEXT NOT NULL, choice_key TEXT NOT NULL, value TEXT NOT NULL, value_source TEXT, value_source_id TEXT)");
$db->exec("CREATE TABLE character_skills (id INTEGER PRIMARY KEY, character_id INTEGER NOT NULL, skill TEXT NOT NULL, proficient INTEGER NOT NULL, expertise INTEGER NOT NULL, bonus INTEGER NOT NULL)");
$db->exec("CREATE TABLE character_items (id INTEGER PRIMARY KEY, character_id INTEGER NOT NULL, name TEXT NOT NULL)");
$db->exec("INSERT INTO characters VALUES (1, 7, 'Prueba', 1, 0, 16, 14, 12, 10, 13, 8, 8, 12, 3, 12)");
$db->exec("INSERT INTO character_entities (character_id, entity_type, entity_name, source, source_id) VALUES (1, 'class', 'Fighter', 'PHB', 'Fighter|PHB'), (1, 'species', 'Elf', 'PHB', 'Elf|PHB')");
$db->exec("INSERT INTO character_choices (character_id, source_type, source_id, choice_key, value) VALUES (1, 'species', 'Elf|PHB', 'anterior', '\"conservada\"')");
$db->exec("INSERT INTO character_skills (character_id, skill, proficient, expertise, bonus) VALUES (1, 'Athletics', 1, 0, 5)");
$db->exec("INSERT INTO character_items (character_id, name) VALUES (1, 'Espada')");
$contexto = cargarPersonajeSubida($db, 7, 1);
$avance = analizarSubida($contexto);
comprobarSubida($avance["caras"] === 10 && $avance["nivel"] === 2 && !$avance["asi"] && !$avance["pendientes"], "El avance automático del guerrero no es correcto.");
comprobarSubida(in_array("Action Surge", array_column(array_column($avance["rasgos"], "entidad"), "entity_name"), true), "Falta el rasgo del nuevo nivel.");
rechazarSubida(function () use ($contexto, $avance) { validarSubida($contexto, $avance, ["pg" => 0]); }, "Se aceptó un dado de golpe igual a cero.");
rechazarSubida(function () use ($contexto, $avance) { validarSubida($contexto, $avance, ["pg" => 11]); }, "Se aceptó un dado de golpe excesivo.");
rechazarSubida(function () use ($db) { cargarPersonajeSubida($db, 8, 1); }, "Se permitió acceder a un personaje ajeno.");
$original = ["personaje" => $contexto["personaje"], "entidades" => $contexto["entidades"]];
guardarSubida($db, 7, 1, $original, ["pg" => 6]);
$actual = $db->query("SELECT * FROM characters WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
comprobarSubida((int)$actual["level"] === 2 && (int)$actual["hp"] === 14 && (int)$actual["max_hp"] === 18 && (int)$actual["temporary_hp"] === 3, "No se aplicaron los PG o el nivel correctamente.");
comprobarSubida((int)$db->query("SELECT COUNT(*) FROM character_items")->fetchColumn() === 1 && (int)$db->query("SELECT COUNT(*) FROM character_choices WHERE choice_key = 'anterior'")->fetchColumn() === 1, "No se conservaron los datos anteriores.");
rechazarSubida(function () use ($db, $original) { guardarSubida($db, 7, 1, $original, ["pg" => 6]); }, "Se permitió repetir una subida antigua.");

$db->exec("INSERT INTO characters VALUES (2, 7, 'Bárbaro', 3, 0, 16, 14, 12, 10, 13, 8, 30, 30, 0, 12)");
$db->exec("INSERT INTO character_entities (character_id, entity_type, entity_name, source, source_id) VALUES (2, 'class', 'Barbarian', 'PHB', 'Barbarian|PHB'), (2, 'subclass', 'Path of the Berserker', 'PHB', 'Path of the Berserker|PHB|Barbarian|PHB|Berserker')");
$contexto = cargarPersonajeSubida($db, 7, 2);
$avance = analizarSubida($contexto);
comprobarSubida($avance["asi"] && !$avance["pendientes"], "No se detectó una mejora de características disponible.");
$atributos = ["str" => 1, "dex" => 0, "con" => 0, "int" => 0, "wis" => 1, "cha" => 0];
$seleccion = ["pg" => 7, "modo" => "uno", "atributos" => $atributos];
comprobarSubida(validarSubida($contexto, $avance, $seleccion)["incrementos"] === $atributos, "No se aceptó una mejora repartida.");
$invalida = $seleccion;
$invalida["atributos"]["str"] = 2;
$invalida["atributos"]["wis"] = 0;
rechazarSubida(function () use ($contexto, $avance, $invalida) { validarSubida($contexto, $avance, $invalida); }, "Se aceptó +2 en la opción +1/+1.");
$invalida["modo"] = "dos";
comprobarSubida(validarSubida($contexto, $avance, $invalida)["incrementos"]["str"] === 2, "No se aceptó +2 en una característica.");
$contextoLimite = $contexto;
$contextoLimite["personaje"]["strength"] = 19;
rechazarSubida(function () use ($contextoLimite, $avance, $invalida) { validarSubida($contextoLimite, $avance, $invalida); }, "Se ignoró el máximo de la mejora indicado por 5etools.");
$invalida["atributos"]["str"] = -1;
rechazarSubida(function () use ($contexto, $avance, $invalida) { validarSubida($contexto, $avance, $invalida); }, "Se permitió reducir una característica.");
$dote = ["pg" => 7, "modo" => "dote", "dote" => "Actor|PHB"];
comprobarSubida(validarSubida($contexto, $avance, $dote)["incrementos"]["cha"] === 1, "No se resolvió la mejora fija de la dote.");
$doteElegida = ["pg" => 7, "modo" => "dote", "dote" => "Elven Accuracy|XGE", "dote_atributos" => ["reparto" => "0", "atributos" => ["dex"]]];
comprobarSubida(validarSubida($contexto, $avance, $doteElegida)["incrementos"]["dex"] === 1, "No se resolvió la mejora elegida de la dote.");
rechazarSubida(function () use ($contexto, $avance) { validarSubida($contexto, $avance, ["pg" => 7, "modo" => "dote", "dote" => "Tough|PHB"]); }, "Se omitió un efecto de dote no implementado.");
$original = ["personaje" => $contexto["personaje"], "entidades" => $contexto["entidades"]];
guardarSubida($db, 7, 2, $original, $dote);
comprobarSubida((int)$db->query("SELECT charisma FROM characters WHERE id = 2")->fetchColumn() === 9, "No se guardó la mejora de la dote.");
comprobarSubida((int)$db->query("SELECT COUNT(*) FROM character_entities WHERE character_id = 2 AND source_id = 'Actor|PHB'")->fetchColumn() === 1, "No se guardó la dote.");
comprobarSubida((int)$db->query("SELECT COUNT(*) FROM character_choices WHERE character_id = 2 AND choice_key = 'nivel.4.dote' AND value_source_id = 'Actor|PHB'")->fetchColumn() === 1, "No se vinculó la dote a la subida.");
$db->exec("INSERT INTO character_skills (character_id, skill, proficient, expertise, bonus) VALUES (2, 'Perception', 1, 0, 3), (2, 'Athletics', 1, 1, 7)");
$nuevoContexto = cargarPersonajeSubida($db, 7, 2);
guardarSubida($db, 7, 2, ["personaje" => $nuevoContexto["personaje"], "entidades" => $nuevoContexto["entidades"]], ["pg" => 7]);
comprobarSubida((int)$db->query("SELECT bonus FROM character_skills WHERE character_id = 2 AND skill = 'Perception'")->fetchColumn() === 4, "No se actualizó el bono de competencia.");
comprobarSubida((int)$db->query("SELECT bonus FROM character_skills WHERE character_id = 2 AND skill = 'Athletics'")->fetchColumn() === 9, "No se actualizó el bono de pericia.");

$db->exec("INSERT INTO characters VALUES (3, 7, 'Mago', 1, 0, 10, 10, 10, 16, 10, 10, 6, 6, 0, 10)");
$db->exec("INSERT INTO character_entities (character_id, entity_type, entity_name, source, source_id) VALUES (3, 'class', 'Wizard', 'PHB', 'Wizard|PHB')");
$mago = cargarPersonajeSubida($db, 7, 3);
$avanceMago = analizarSubida($mago);
comprobarSubida((bool)$avanceMago["pendientes"], "No se detectaron los conjuros del mago.");
rechazarSubida(function () use ($db, $mago) { guardarSubida($db, 7, 3, ["personaje" => $mago["personaje"], "entidades" => $mago["entidades"]], ["pg" => 4]); }, "Se guardó una subida con decisiones pendientes.");
comprobarSubida((int)$db->query("SELECT level FROM characters WHERE id = 3")->fetchColumn() === 1, "No se revirtió la subida rechazada.");
$db->exec("INSERT INTO characters VALUES (4, 7, 'Caballero', 3, 0, 16, 14, 12, 10, 13, 8, 30, 30, 0, 12)");
$db->exec("INSERT INTO character_entities (character_id, entity_type, entity_name, source, source_id) VALUES (4, 'class', 'Fighter', 'PHB', 'Fighter|PHB'), (4, 'subclass', 'Eldritch Knight', 'PHB', 'Eldritch Knight|PHB|Fighter|PHB|Eldritch Knight')");
comprobarSubida((bool)analizarSubida(cargarPersonajeSubida($db, 7, 4))["pendientes"], "No se detectó la progresión mágica de la subclase.");
$db->exec("INSERT INTO characters VALUES (5, 7, 'Máximo', 20, 0, 16, 14, 12, 10, 13, 8, 30, 30, 0, 12)");
$db->exec("INSERT INTO character_entities (character_id, entity_type, entity_name, source, source_id) VALUES (5, 'class', 'Fighter', 'PHB', 'Fighter|PHB')");
rechazarSubida(function () use ($db) { analizarSubida(cargarPersonajeSubida($db, 7, 5)); }, "Se permitió subir por encima del máximo de la clase.");

$db->exec("INSERT INTO characters VALUES (6, 7, 'Rollback', 1, 0, 16, 14, 12, 10, 13, 8, 8, 12, 3, 12)");
$db->exec("INSERT INTO character_entities (character_id, entity_type, entity_name, source, source_id) VALUES (6, 'class', 'Fighter', 'PHB', 'Fighter|PHB')");
$rollback = cargarPersonajeSubida($db, 7, 6);
$db->exec("CREATE TRIGGER fallo_eleccion BEFORE INSERT ON character_choices BEGIN SELECT RAISE(ABORT, 'fallo simulado'); END");
rechazarSubida(function () use ($db, $rollback) { guardarSubida($db, 7, 6, ["personaje" => $rollback["personaje"], "entidades" => $rollback["entidades"]], ["pg" => 6]); }, "No se detectó el fallo de escritura.");
comprobarSubida((int)$db->query("SELECT level FROM characters WHERE id = 6")->fetchColumn() === 1 && (int)$db->query("SELECT COUNT(*) FROM character_entities WHERE character_id = 6")->fetchColumn() === 1, "El fallo no revirtió el nivel y los rasgos.");
$db->exec("INSERT INTO characters VALUES (7, 7, 'Dote anterior', 1, 0, 16, 14, 12, 10, 13, 8, 8, 12, 3, 12)");
$db->exec("INSERT INTO character_entities (character_id, entity_type, entity_name, source, source_id) VALUES (7, 'class', 'Fighter', 'PHB', 'Fighter|PHB'), (7, 'feat', 'Tough', 'PHB', 'Tough|PHB')");
comprobarSubida((bool)analizarSubida(cargarPersonajeSubida($db, 7, 7))["pendientes"], "No se detectó el efecto por nivel de una dote anterior.");
echo "Subida de nivel: pruebas correctas (SQLite en memoria).\n";
