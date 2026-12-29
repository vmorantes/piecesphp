#!/bin/bash

# Recibe un diseño: lo comprueba, lo coloca en el sitio y dice qué páginas cambiaron. No commitea.
#
# Uso: bin/public-site-compile <zip o carpeta> [check=yes] [remove-pages=yes]
#
# Cómo se usa: files/design/LEEME.md. Lo escribe bin/cli public-site-project-files; cambiado a mano, ya no lo pone al día.
# Huella: {{fingerprint}}

para() { echo "ERROR: $1" >&2; exit 1; }

rutas=0
datos=()
for dato in "$@"; do
    # Lo que no es «nombre=valor» es la ruta de la entrega, y se entiende desde la carpeta de quien escribe la orden.
    if [ -e "$dato" ] || [[ ! "$dato" =~ ^[a-z][a-z-]*= ]]; then dato="package=$dato"; fi
    if [[ "$dato" == package=?* ]]; then
        ruta="${dato#package=}"
        ruta="${ruta/#"~/"/"$HOME/"}"
        [[ "$ruta" == /* ]] || ruta="$PWD/$ruta"
        [[ "$ruta" != *=* ]] || para "la ruta no puede llevar el signo «=»: cambia ese nombre y repite. Es $ruta"
        dato="package=$ruta"
        rutas=$((rutas + 1))
    fi
    datos+=("$dato")
done
[ "$rutas" -eq 1 ] || para "hace falta la ruta de la entrega, y solo una; si lleva espacios, entre comillas. Uso: bin/public-site-compile \"/ruta/a/la-entrega.zip\" [check=yes] [remove-pages=yes]"

cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/.." || exit 1
PCSPHP_PUBLIC_SITE_SCRIPT=bin/public-site-compile exec bin/cli public-site-update site={{site}} "${datos[@]}"
