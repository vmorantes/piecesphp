#!/bin/bash

#==============================================
# Ajustes generales de permisos en proyectos de PiecesPHP.
#==============================================

#Primera orden, en sintaxis de sh: con dash, lo propio de bash de más abajo no se ejecutaría como se espera.
if [ -z "${BASH_VERSION:-}" ]; then echo "Error: ejecuta este guion con bash, no con sh." >&2; exit 1; fi

# >>> raíz del guion
#Sin comillas, un espacio en la ruta deja SCRIPT_DIR vacío y el chown cae sobre la carpeta del que llama.
if [ -z "${BASH_SOURCE[0]:-}" ]; then
    echo "Error: ejecuta este guion por su ruta (bash <ruta>/permissions-and-property.sh), no por la entrada estándar." >&2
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
if ! { [ -f "$SCRIPT_DIR/src/app/config/writable-dirs.txt" ] && [ -f "$SCRIPT_DIR/permissions-and-property.sh" ]; }; then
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
export SRC_DIR="$SCRIPT_DIR/src"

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

# Carpeta de claves de la raíz (el llavero de la aplicación, ADR 0061): la escriben la terminal y el servidor web.
#Con private/secure-keys en uso no se crea la de la raíz: AppKeyring::directory() la miraría primero y cambiaría de llavero.
# >>> carpeta de claves
#Lo que el servidor web puede escribir aquí no se ajusta siguiendo enlaces.
KEYS_DIR="$SCRIPT_DIR/secure-keys"
KEYS_FILE="$KEYS_DIR/app-key.json"

cd "$SCRIPT_DIR" || exit 1

if [ -L "$KEYS_DIR" ] || [ -L "$KEYS_FILE" ]; then
    echo -e "\n[!] Error: $KEYS_DIR o su app-key.json es un enlace simbólico; no se toca la carpeta de claves." >&2
    KEYS_FAILED=1
elif [ ! -d "$KEYS_DIR" ] && [ -d "$SCRIPT_DIR/private/secure-keys" ]; then
    echo -e "\n[!] Se usa private/secure-keys: no se crea $KEYS_DIR (ajuste esa carpeta a mano: grupo $GROUP_OWNER, 2770; app-key.json 0640)."
else
    echo -e "\n[+] Carpeta de claves: $KEYS_DIR ($USER_OWNER:$GROUP_OWNER, 2770; app-key.json 0640)"
    if [ ! -d "$KEYS_DIR" ]; then
        mkdir -p "$KEYS_DIR"
    fi
    sudo chown -h "$USER_OWNER":"$GROUP_OWNER" "$KEYS_DIR"
    sudo find -P "$KEYS_DIR" -maxdepth 0 -type d -exec chmod 2770 {} +
    if [ -f "$KEYS_FILE" ]; then
        sudo chown -h "$USER_OWNER":"$GROUP_OWNER" "$KEYS_FILE"
        sudo find -P "$KEYS_FILE" -maxdepth 0 -type f -exec chmod 0640 {} +
    fi
fi
# <<< carpeta de claves

# Permisos de scripts de utilidad
export EXECUTABLES_DIR="${SCRIPT_DIR}/bin"

cd "$EXECUTABLES_DIR" || exit 1

echo -e "\n[+] Estableciendo permisos de utilidades en $EXECUTABLES_DIR"
echo -e "\n\t[+] scripts: +x"
echo -e "\n\t[+] scripts: 744"
echo -e "\n\t[+] scripts: $USER_OWNER:$USER_OWNER"

EXECUTABLES_FILES=(
    "node/copyDependencies.sh"
    "cli"
    "package-css"
    "phpstan"
    "pieces-completion.zsh"
    "pieces-completion.bash"
)


for file in "${EXECUTABLES_FILES[@]}"; do
    if [ -f "$file" ]; then
        echo -e "\n\t->[+] Permisos para $file"
        sudo chmod +x "$file"
        sudo chmod 744 "$file"
        sudo chown "$USER_OWNER":"$USER_OWNER" "$file"
    fi
done

cd "$SCRIPT_DIR" || exit 1

if [ -n "${KEYS_FAILED:-}" ]; then
    echo -e "\n[!] Procedimiento finalizado con errores: revise la carpeta de claves." >&2
    exit 1
fi

echo -e "\n[+] Procedimiento finalizado."
