#!/bin/bash

#==============================================
# Ajustes generales de permisos en proyectos de PiecesPHP.
#==============================================

#Primera orden, en sintaxis de sh: con dash, lo propio de bash de más abajo no se ejecutaría como se espera.
if [ -z "${BASH_VERSION:-}" ]; then echo "Error: ejecuta este guion con bash, no con sh." >&2; exit 1; fi

# >>> raíz del guion
#Sin comillas, un espacio en la ruta deja SCRIPT_DIR vacío y el chown cae sobre la carpeta del que llama.
if [ -z "${BASH_SOURCE[0]:-}" ]; then
    echo "Error: ejecuta este guion por su ruta (bash <ruta>/permissions.sh), no por la entrada estándar." >&2
    exit 1
fi
SCRIPT_PATH=$(readlink -f -- "${BASH_SOURCE[0]}")
SCRIPT_DIR=""
if [ -n "$SCRIPT_PATH" ]; then
    SCRIPT_DIR=$(cd "$(dirname -- "$SCRIPT_PATH")" && pwd -P)
fi
if [ -z "$SCRIPT_DIR" ]; then
    echo "Error: no se pudo resolver la carpeta del guion; no se ha cambiado nada." >&2
    exit 1
fi
if ! { [ -f "$SCRIPT_DIR/app/config/writable-dirs.txt" ] && [ -f "$SCRIPT_DIR/permissions.sh" ]; }; then
    echo "Error: $SCRIPT_DIR no es la carpeta de un proyecto PiecesPHP; no se ha cambiado nada." >&2
    exit 1
fi
cd "$SCRIPT_DIR" || exit 1
# <<< raíz del guion

# Establecer variables utilitarias
echo -n "Ingrese del usuario propietario (defecto: ${USER}): "
read -r INPUT_OWNER_USER

echo -n "Ingrese del grupo propietario (defecto: www-data): "
read -r INPUT_OWNER_GROUP

export USER_OWNER=${INPUT_OWNER_USER:="$USER"}
export GROUP_OWNER=${INPUT_OWNER_GROUP:="www-data"}

# Moverse a carpeta src
export SRC_DIR="$SCRIPT_DIR"

echo -e "\n[+] Carpeta src: $SRC_DIR"

cd "$SRC_DIR" || exit 1

# Ajustes de propiedad
echo -e "\n[+] Estableciendo propiedad ($USER_OWNER:$GROUP_OWNER)..."
sudo chown -R "$USER_OWNER":"$GROUP_OWNER" .

# Permisos restrictivos generales
echo -e "\n[+] Estableciendo permisos generales (755 para directorios, 644 para archivos y 755 para lo que git tiene como ejecutable)..."
find . -type d -exec chmod 755 {} \;
find . -type f -exec chmod 644 {} \;

# >>> modos ejecutables
#Lo que git versiona como ejecutable (100755) recupera el 755 que le quitó la línea anterior; src/permissions.sh, siempre.
#Un enlace o una ruta del índice que salga de src/ no se toca: el índice puede venir de un repositorio que no es este.
SRC_REAL=$(realpath -e -- "$SRC_DIR")
if [ ! -L "$SRC_DIR/permissions.sh" ]; then
    chmod 755 "$SRC_DIR/permissions.sh"
fi
if git -C "$SRC_DIR" rev-parse --is-inside-work-tree >/dev/null 2>&1; then
    git -C "$SRC_DIR" ls-files -s -z -- . | while IFS= read -r -d '' entry; do
        case "$entry" in
            100755\ *)
                path="${entry#*$'\t'}"
                real=$(realpath -e -- "$SRC_DIR/$path" 2>/dev/null)
                if [ ! -L "$SRC_DIR/$path" ] && [ -f "$SRC_DIR/$path" ] && [ -n "$real" ] && [ "${real#"$SRC_REAL"/}" != "$real" ]; then
                    chmod 755 "$SRC_DIR/$path"
                fi
                ;;
        esac
    done
fi
# <<< modos ejecutables

# Directorios de aplicación que requieren permisos de escritura
echo -e "\n[+] Estableciendo permisos para directorios de aplicación que requieren permisos de escritura..."
echo -e "\n\t[+] Directorios: 2775 y archivos: 664"

#La lista vive en app/config/writable-dirs.txt (relativa a src/): la leen los dos guiones y la Salud de la instalación.
mapfile -t WRITABLE_DIRS < <(grep -v -e '^#' -e '^[[:space:]]*$' "app/config/writable-dirs.txt")

for dir in "${WRITABLE_DIRS[@]}"; do
    if [ -d "$dir" ]; then
        echo -e "\n\t->[+] Permisos para $dir"
        # Directorios
        find "$dir" -type d -exec chmod 2775 {} \;
        # Archivos
        find "$dir" -type f -exec chmod 664 {} \;
    fi
done

cd "$SCRIPT_DIR" || exit 1

echo -e "\n[+] Procedimiento finalizado."
