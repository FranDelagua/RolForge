const media = document.getElementById("usar-media");
if (media) {
    const manual = document.getElementById("pg-manual");
    const pg = document.getElementById("pg");
    function actualizarPG() {
        manual.hidden = media.checked;
        pg.disabled = media.checked;
        pg.required = !media.checked;
    }
    media.addEventListener("change", actualizarPG);
    actualizarPG();
}

const puntos = document.getElementById("atributos-puntos");
if (puntos) {
    const filas = Array.from(puntos.querySelectorAll("[data-atributo]"));
    const siguiente = document.getElementById("siguiente");
    const maximo = Number(puntos.dataset.maximo);
    function actualizarPuntos() {
        const total = filas.reduce(function (suma, fila) {
            return suma + Number(fila.querySelector("input").value);
        }, 0);
        document.getElementById("puntos-restantes").textContent = 2 - total;
        siguiente.disabled = total !== 2;
        filas.forEach(function (fila) {
            const valor = Number(fila.querySelector("input").value);
            fila.querySelector("[data-valor]").textContent = Number(fila.dataset.base) + valor;
            fila.querySelector('[data-cambiar="-1"]').disabled = valor === 0;
            fila.querySelector('[data-cambiar="1"]').disabled = valor >= maximo || total >= 2 ||
                Number(fila.dataset.base) + valor >= Number(fila.dataset.limite);
        });
    }
    filas.forEach(function (fila) {
        fila.querySelectorAll("[data-cambiar]").forEach(function (boton) {
            boton.addEventListener("click", function () {
                const campo = fila.querySelector("input");
                const nuevo = Number(campo.value) + Number(boton.dataset.cambiar);
                const total = filas.reduce(function (suma, otra) { return suma + Number(otra.querySelector("input").value); }, 0);
                if (nuevo < 0 || nuevo > maximo || total + Number(boton.dataset.cambiar) > 2 ||
                    (nuevo > Number(campo.value) && Number(fila.dataset.base) + nuevo > Number(fila.dataset.limite))) return;
                campo.value = nuevo;
                actualizarPuntos();
            });
        });
    });
    actualizarPuntos();
}

const atributosDote = document.getElementById("atributos-dote");
if (atributosDote) {
    const variantes = JSON.parse(atributosDote.dataset.variantes);
    const nombres = JSON.parse(atributosDote.dataset.nombres);
    let seleccion = JSON.parse(atributosDote.dataset.seleccion);
    const reparto = document.getElementById("reparto");
    function dibujarDote() {
        atributosDote.replaceChildren();
        const variante = variantes[Number(reparto.value)];
        Object.entries(variante.fijos).forEach(function ([atributo, cantidad]) {
            const linea = document.createElement("p");
            linea.textContent = nombres[atributo] + " +" + cantidad;
            atributosDote.appendChild(linea);
        });
        variante.incrementos.forEach(function (cantidad, indice) {
            const etiqueta = document.createElement("label");
            etiqueta.textContent = "Característica +" + cantidad + " ";
            const selector = document.createElement("select");
            selector.name = "dote_atributos[atributos][]";
            selector.required = true;
            selector.add(new Option("Elegir característica", ""));
            variante.opciones.forEach(function (atributo) { selector.add(new Option(nombres[atributo], atributo)); });
            selector.value = seleccion[indice] || "";
            etiqueta.appendChild(selector);
            atributosDote.appendChild(etiqueta);
        });
    }
    reparto.addEventListener("change", function () { seleccion = []; dibujarDote(); });
    dibujarDote();
}
