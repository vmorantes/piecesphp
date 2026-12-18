#!/bin/bash

#==============================================
# Ajustes generales de permisos en proyectos de PiecesPHP.
# Ejecútelo con el servidor web detenido: mientras corre, nada más debe escribir en el proyecto.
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
SRC_ID=$(stat -L -c '%d:%i' -- src)
# <<< raíz del guion

# >>> enlaces duros protegidos
#Sin esta protección del sistema, cambiar propietarios y modos no es seguro: se para antes de cambiar nada.
if [ "$(cat /proc/sys/fs/protected_hardlinks 2>/dev/null)" != "1" ]; then
    echo "Error: el sistema no tiene activado fs.protected_hardlinks (debe valer 1); no se ha cambiado nada. Actívelo (sysctl fs.protected_hardlinks=1) y vuelva a ejecutar el guion." >&2
    exit 1
fi
# <<< enlaces duros protegidos

echo -e "Aviso: detenga el servidor web antes de continuar; el guion cuenta con que nada más escriba en el proyecto mientras corre.\n"

# Establecer variables utilitarias
echo -n "Ingrese del usuario propietario (defecto: ${USER}): "
read -r INPUT_OWNER_USER

echo -n "Ingrese del grupo propietario (defecto: www-data): "
read -r INPUT_OWNER_GROUP

export USER_OWNER=${INPUT_OWNER_USER:="$USER"}
export GROUP_OWNER=${INPUT_OWNER_GROUP:="www-data"}

# >>> operador y grupo
#Root solo cambia propietarios; los modos los cambia el propietario, que tiene que ser quien ejecuta el guion.
if [ "$(id -u)" = "0" ]; then
    echo "Error: no ejecute este guion como root ni con sudo; ejecútelo con la cuenta propietaria del proyecto, que pedirá sudo cuando haga falta. No se ha cambiado nada." >&2
    exit 1
fi
if [ "$USER_OWNER" != "$(id -un)" ]; then
    echo "Error: el propietario ($USER_OWNER) tiene que ser la cuenta que ejecuta el guion ($(id -un)); ejecútelo con esa cuenta. No se ha cambiado nada." >&2
    exit 1
fi
if ! getent passwd "$USER_OWNER" >/dev/null || ! getent group "$GROUP_OWNER" >/dev/null; then
    echo "Error: no existe el usuario $USER_OWNER o el grupo $GROUP_OWNER; no se ha cambiado nada." >&2
    exit 1
fi
# <<< operador y grupo

# >>> carpetas de la raíz
#Los ajustes de la carpeta de claves y de bin/ cuentan con que la raíz, bin/ y bin/node (si es una carpeta)
#sean del propietario y no las pueda escribir nadie más.
for dir in "$SCRIPT_DIR" "$SCRIPT_DIR/bin" "$SCRIPT_DIR/bin/node"; do
    if [ "$dir" = "$SCRIPT_DIR/bin/node" ] && { [ -L "$dir" ] || [ ! -e "$dir" ]; }; then
        continue
    fi
    if [ -L "$dir" ] || [ ! -d "$dir" ] || [ "$(find -P "$dir" -maxdepth 0 -user "$USER_OWNER" ! -perm /022 -print 2>/dev/null)" != "$dir" ]; then
        echo "Error: $dir tiene que ser una carpeta de $USER_OWNER sin escritura para el grupo ni para otros; no se ha cambiado nada. Ajústela (chown $USER_OWNER y chmod go-w) y vuelva a ejecutar el guion." >&2
        exit 1
    fi
done
# <<< carpetas de la raíz

# Moverse a carpeta src
export SRC_DIR="$SCRIPT_DIR/src"

echo -e "\n[+] Carpeta src: $SRC_DIR"

# >>> carpeta comprobada
#Entre la validación y el chown están las preguntas: se sigue solo si src/ es la misma carpeta (dispositivo:inodo).
cd "$SRC_DIR" || exit 1
if [ -z "${SRC_ID:-}" ]; then
    echo "Error: no se pudo identificar la carpeta $SRC_DIR al empezar; no se ha cambiado nada." >&2
    exit 1
fi
if [ "$(stat -c '%d:%i' -- .)" != "$SRC_ID" ]; then
    echo "Error: $SRC_DIR ya no es la carpeta que se comprobó al empezar; no se ha cambiado nada." >&2
    exit 1
fi
# <<< carpeta comprobada

# >>> cierre del árbol
#Root solo cambia propietarios, y sin seguir enlaces; todos los modos los cambia el propietario.
mapfile -t WRITABLE_DIRS < <(grep -v -e '^#' -e '^[[:space:]]*$' "app/config/writable-dirs.txt" | sed 's/\r$//')
#Un archivo de las carpetas escribibles con más de un nombre detiene el guion.
writable_hardlinks() {
    local dir
    for dir in "${WRITABLE_DIRS[@]}"; do
        if [ -d "$dir" ] && [ -n "$(find "$dir" -type f -links +1 -print -quit 2>/dev/null)" ]; then
            echo -e "\n[!] Error: en $dir hay archivos con más de un enlace duro. El guion se detiene aquí: revise esos archivos y vuelva a ejecutarlo." >&2
            return 0
        fi
    done
    return 1
}
if writable_hardlinks; then
    exit 1
fi

# Ajustes de propiedad
echo -e "\n[+] Estableciendo propiedad ($USER_OWNER:$GROUP_OWNER)..."
sudo chown -R "$USER_OWNER":"$GROUP_OWNER" .

# Permisos restrictivos generales
echo -e "\n[+] Estableciendo permisos generales (755 para directorios, 644 para archivos y 755 para lo que git tiene como ejecutable)..."
#De arriba abajo, cada carpeta pasa a 755 antes de que se lea lo que contiene; lo que no es del propietario no se recorre.
find . -type d \( ! -user "$USER_OWNER" -prune -o -exec chmod 755 {} \; \)

#Todo tiene que haber quedado del propietario y sin carpetas abiertas.
OPEN_ENTRY=$(find . \( ! -user "$USER_OWNER" -o \( -type d -perm /022 \) \) -print -quit 2>&1)
if [ $? -ne 0 ] || [ -n "$OPEN_ENTRY" ]; then
    echo -e "\n[!] Error: algo quedó sin cerrar o con otro propietario ($OPEN_ENTRY); suele ser algo creado mientras el guion corría. Detenga el servidor web y vuelva a ejecutar el guion." >&2
    exit 1
fi

#Cada entrada de la lista: relativa, sin «..», una carpeta de src/ sin enlaces por medio y sin contener a otra.
SRC_REAL=$(pwd -P)
for dir in "${WRITABLE_DIRS[@]}"; do
    bad=0
    case "/$dir/" in
        //* | */../* | */./*) bad=1 ;;
    esac
    if [ "$bad" = 0 ] && { [ -e "$dir" ] || [ -L "$dir" ]; } && [ "$(realpath -e -- "$dir" 2>/dev/null)" != "$SRC_REAL/$dir" ]; then
        bad=1
    fi
    for other in "${WRITABLE_DIRS[@]}"; do
        case "$other/" in
            "$dir"/?*) bad=1 ;;
        esac
    done
    if [ "$bad" = 1 ]; then
        echo -e "\n[!] Error: la entrada «$dir» de app/config/writable-dirs.txt no es válida: tiene que ser una carpeta de src/, relativa, sin «..», sin enlaces y sin contener a otra de la lista. Las carpetas quedan cerradas (755) y el guion se detiene aquí." >&2
        exit 1
    fi
done

if writable_hardlinks; then
    exit 1
fi

find . -type f -exec chmod 644 {} \;
# <<< cierre del árbol

# >>> modos ejecutables
#Lo que git versiona como ejecutable (100755) recupera el 755 que le quitó la línea anterior; src/permissions.sh, siempre.
#Un enlace o una ruta del índice que salga de src/ no se toca: el índice puede venir de un repositorio que no es este.
SRC_REAL=$(pwd -P)
if [ ! -L permissions.sh ]; then
    chmod 755 -- ./permissions.sh
fi
if git -C . rev-parse --is-inside-work-tree >/dev/null 2>&1; then
    git -C . ls-files -s -z -- . | while IFS= read -r -d '' entry; do
        case "$entry" in
            100755\ *)
                path="${entry#*$'\t'}"
                real=$(realpath -e -- "./$path" 2>/dev/null)
                if [ ! -L "./$path" ] && [ -f "./$path" ] && [ -n "$real" ] && [ "${real#"$SRC_REAL"/}" != "$real" ]; then
                    chmod 755 -- "./$path"
                fi
                ;;
        esac
    done
fi
# <<< modos ejecutables

# Directorios de aplicación que requieren permisos de escritura
echo -e "\n[+] Estableciendo permisos para directorios de aplicación que requieren permisos de escritura..."
echo -e "\n\t[+] Directorios: 2775 y archivos: 664"

# >>> carpetas escribibles
#La lista vive en app/config/writable-dirs.txt (relativa a src/): la leen los dos guiones y la Salud de la instalación.
mapfile -t WRITABLE_DIRS < <(grep -v -e '^#' -e '^[[:space:]]*$' "app/config/writable-dirs.txt" | sed 's/\r$//')

#Una sola pasada en postorden, con el árbol ya cerrado: cada carpeta se abre al grupo después de ajustar lo que
#contiene, nunca antes. Solo se ajustan archivos y carpetas.
for dir in "${WRITABLE_DIRS[@]}"; do
    if [ -d "$dir" ]; then
        echo -e "\n\t->[+] Permisos para $dir"
        find "$dir" -depth \( -type f -exec chmod 664 {} \; \) -o \( -type d -exec chmod 2775 {} \; \)
    fi
done
# <<< carpetas escribibles

# Carpeta de claves de la raíz (el llavero de la aplicación, ADR 0061): la escriben la terminal y el servidor web.
#Con private/secure-keys en uso no se crea la de la raíz: AppKeyring::directory() la miraría primero y cambiaría de llavero.
# >>> carpeta de claves
#Mientras se revisa y se ajusta app-key.json, la carpeta queda sin escritura para el grupo; al terminar vuelve a 2770.
KEYS_DIR="$SCRIPT_DIR/secure-keys"
KEYS_FILE="$KEYS_DIR/app-key.json"

cd "$SCRIPT_DIR" || exit 1

if [ -L "$KEYS_DIR" ] || [ -L "$KEYS_FILE" ]; then
    echo -e "\n[!] Error: $KEYS_DIR o su app-key.json es un enlace simbólico. La carpeta de claves NO se ha ajustado (2770 y 0640) y el guion se detiene aquí: ponga la carpeta y el archivo reales en lugar del enlace y vuelva a ejecutarlo." >&2
    exit 1
elif [ ! -d "$KEYS_DIR" ] && [ -d "$SCRIPT_DIR/private/secure-keys" ]; then
    echo -e "\n[!] Se usa private/secure-keys: no se crea $KEYS_DIR (ajuste esa carpeta a mano: grupo $GROUP_OWNER, 2770; app-key.json 0640)."
else
    echo -e "\n[+] Carpeta de claves: $KEYS_DIR ($USER_OWNER:$GROUP_OWNER, 2770; app-key.json 0640)"
    if [ ! -d "$KEYS_DIR" ]; then
        mkdir -p "$KEYS_DIR"
    fi
    sudo chown -h "$USER_OWNER":"$GROUP_OWNER" -- "$KEYS_DIR"
    chmod 2750 -- "$KEYS_DIR"
    if [ -e "$KEYS_FILE" ] || [ -L "$KEYS_FILE" ]; then
        if [ -L "$KEYS_FILE" ] || [ ! -f "$KEYS_FILE" ] || [ "$(stat -c '%h' -- "$KEYS_FILE")" != "1" ]; then
            echo -e "\n[!] Error: $KEYS_FILE no es un archivo normal con un solo enlace duro. La carpeta de claves queda en 2750 (el servidor web no puede escribir en ella), app-key.json NO se ha ajustado y el guion se detiene aquí: ponga en su lugar un archivo normal y vuelva a ejecutarlo." >&2
            exit 1
        fi
        sudo chown -h "$USER_OWNER":"$GROUP_OWNER" -- "$KEYS_FILE"
        chmod 0640 -- "$KEYS_FILE"
    fi
    chmod 2770 -- "$KEYS_DIR"
fi
# <<< carpeta de claves

# Permisos de scripts de utilidad
export EXECUTABLES_DIR="${SCRIPT_DIR}/bin"

cd "$EXECUTABLES_DIR" || exit 1

echo -e "\n[+] Estableciendo permisos de utilidades en $EXECUTABLES_DIR"
echo -e "\n\t[+] scripts: +x"
echo -e "\n\t[+] scripts: 744"
echo -e "\n\t[+] scripts: $USER_OWNER:$USER_OWNER"

# >>> utilidades de bin
EXECUTABLES_FILES=(
    "node/copyDependencies.sh"
    "cli"
    "package-css"
    "phpstan"
    "pieces-completion.zsh"
    "pieces-completion.bash"
)

#Ni enlaces ni rutas que salgan de bin/: se cambiaría el dueño o el modo de otro archivo.
BIN_REAL=$(realpath -e -- "$EXECUTABLES_DIR")
for file in "${EXECUTABLES_FILES[@]}"; do
    real=$(realpath -e -- "$file" 2>/dev/null)
    if [ ! -L "$file" ] && [ -f "$file" ] && [ -n "$real" ] && [ -n "$BIN_REAL" ] && [ "${real#"$BIN_REAL"/}" != "$real" ]; then
        echo -e "\n\t->[+] Permisos para $file"
        sudo chown -h "$USER_OWNER":"$USER_OWNER" -- "$file"
        chmod 744 -- "$file"
    fi
done
# <<< utilidades de bin

cd "$SCRIPT_DIR" || exit 1

echo -e "\n[+] Procedimiento finalizado."
