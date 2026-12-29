#!/bin/bash

# Deja el zip para el diseñador en files/design/paquetes/, con el diseño tal como está en el último commit.
#
# Uso: bin/public-site-package [destination=<carpeta nueva, fuera del proyecto>] [force=yes]
#
# Cómo se usa: files/design/LEEME.md. Lo escribe bin/cli public-site-project-files; cambiado a mano, ya no lo pone al día.
# Huella: {{fingerprint}}

para() { echo "ERROR: $1" >&2; exit 1; }

datos=()
for dato in "$@"; do
    [[ "$dato" =~ ^[a-z][a-z-]*= ]] || para "no se entiende «$dato». Para dejar el paquete en otro sitio: bin/public-site-package destination=\"/ruta/a/una/carpeta-nueva\""
    # Una ruta se entiende desde la carpeta de quien escribe la orden.
    if [[ "$dato" =~ ^(destination|from|project-file)=. ]]; then
        ruta="${dato#*=}"
        ruta="${ruta/#"~/"/"$HOME/"}"
        [[ "$ruta" == /* ]] || ruta="$PWD/$ruta"
        [[ "$ruta" != *=* ]] || para "la ruta no puede llevar el signo «=»: cambia ese nombre y repite. Es $ruta"
        dato="${dato%%=*}=$ruta"
    fi
    datos+=("$dato")
done

cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/.." || exit 1
PCSPHP_PUBLIC_SITE_SCRIPT=bin/public-site-package exec bin/cli public-site-export site={{site}} from=files/design/adaptado committed=yes zip=yes "${datos[@]}"
