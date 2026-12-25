#!/bin/bash

#==============================================
# Dueños y permisos de una instalación de PiecesPHP. Uso: bash permissions-and-property.sh --help
# permissions-and-property.sh es el que se edita; src/permissions.sh es su copia idéntica, la que viaja dentro del sitio.
#
# Orden del archivo: la ayuda; lo común; el proceso del sitio (lee, cambia modos y comprueba); quien lo lanza (decide, pide
# confirmación y cambia los dueños). Como root son dos procesos: root no lee nada del sitio.
#==============================================

#Primera orden, en sintaxis de sh: con otro intérprete, lo de más abajo no se ejecutaría como se espera.
if [ -z "${BASH_VERSION:-}" ]; then echo "Error: ejecute este guion con bash, no con sh. No se ha cambiado nada." >&2; exit 1; fi
case ":$SHELLOPTS:" in *:posix:*) echo "Error: ejecute este guion con bash, no con sh. No se ha cambiado nada." >&2; exit 1 ;; esac

SAFE_PATH="/usr/sbin:/usr/bin:/sbin:/bin"
WRITABLE_LIST="app/config/writable-dirs.txt"
PRIVATE_LIST="app/config/private-paths.txt"
#Delante de una entrada privada: el guion la cierra, y nunca la abre más de lo que esté. La lee también SystemHealth.
ONLY_CLOSE="only-close:"
DATABASE_FILE="app/config/database.php"
WEB_MARK="app/cache/web-process.json"
#El mismo plazo que WebProcessMark::TRUST_SECONDS.
MARK_TRUST_SECONDS=172800
#El grupo de la carpeta del sitio cuando la web corre con el dueño: el del servidor de los estáticos en HestiaCP.
FOLDER_GROUP="www-data"
PRIVATE_LINK_TEXT="es un enlace o un archivo, y tiene que ser una carpeta de verdad: ahí va la de claves. Quite el enlace y nada más: no cambie el dueño ni los permisos de lo que haya al otro lado."
#Fuera de las funciones: dentro de una, por la entrada estándar vale «main» y no queda vacía.
SCRIPT_SOURCE="${BASH_SOURCE[0]:-}"

usage() {
    cat <<'HELP'
Ajusta el dueño y los permisos de una instalación de PiecesPHP.

Uso:
  bash permissions-and-property.sh [opciones] [ruta del sitio]
  bash permissions.sh [opciones] [ruta del sitio]        (el mismo guion, dentro del sitio)

La ruta es la carpeta de la aplicación (src/, o public_html en un servidor) o la que contiene src/. Sin ella, la del guion.

Quién lo lanza:
  El dueño del sitio   Ajusta los permisos. Si además hay que cambiar dueños o grupos, usa sudo; si no puede, se para.
  root                 Con la ruta del sitio, y desde el paquete de la versión descomprimido por root fuera del sitio.
                       Nunca el del sitio, ni una copia suya: quien controle el sitio pudo cambiarlo.

Averigua si la web corre con el dueño del sitio o con otro usuario por la marca que la web deja al abrir el sitio.
Antes de cambiar nada enseña lo que va a hacer y pide confirmación.

Opciones:
  --check              Solo dice qué cambiaría.
  --yes                No pide confirmación.
  --same-user          La web corre con el dueño del sitio (HestiaCP): no se mira la marca.
  --web-group=<grupo>  La web corre con otro usuario, de ese grupo (www-data, por ejemplo): no se mira la marca.
  --user=<usuario>     El dueño que tiene que quedar, si la carpeta del sitio es de root.
  --help               Esta ayuda.

Qué deja:
                             La web con el dueño    La web con otro usuario
  Dueño y grupo              usuario:usuario        usuario:grupo de la web
  Carpeta del sitio          usuario:www-data       usuario:grupo de la web
  Carpetas y archivos        755 y 644              755 y 644
  app/config/writable-dirs   755 y 644              2775 y 664
  app/config/private-paths   700 y 600              2770 y 660 (640 lo que la web solo lee)
  Carpeta de claves          700 y 600              2770 y 640

  - Crea las carpetas de app/config/writable-dirs.txt que falten, y la de claves si no hay ninguna.
  - Con la web corriendo como el dueño, a la carpeta del sitio solo le quita la escritura de grupo y de otros.
  - Lo que lleva «only-close:» en app/config/private-paths.txt, y app/config/database.php, solo se cierra: a los demás no se
    les abre más de lo que esté. Si la web no puede leer un archivo así, lo dice con la orden que lo arregla y sale con 1.
  - Un ejecutable pierde el permiso de ejecución (644), salvo este guion y los que git tenga como ejecutables. Como root no
    se consulta git. Los permisos de .git no se tocan, salvo los de una carpeta en la que ni su dueño pueda entrar.
  - Lo montado dentro del sitio no se toca: lo dice y sale con 1.

Salida: 0, todo está como debe; 1, no se terminó (dice qué falta); 2, una opción no vale; 3, con --check, hay cambios.

Ejemplos:
  bash permissions-and-property.sh --check
  bash permissions-and-property.sh --web-group=www-data
  En un servidor, como root, con el paquete de la versión descomprimido en /root/<carpeta>:
    chown -R root:root /root/<carpeta> && chmod -R go-w /root/<carpeta>
    bash /root/<carpeta>/permissions-and-property.sh /home/<usuario>/web/<dominio>/public_html
HELP
}

#════ Lo común ════════════════════════════════════════════════════════════════════════════════════════════════════════

fail() {
    local tail="No se ha cambiado nada."
    if [ "${TOUCHED:-0}" = 1 ]; then tail="NO se ha terminado: corrija eso y vuelva a lanzarlo."; fi
    echo "Error: $1 $tail" >&2
    exit "${2:-1}"
}

#Lo que venga del sitio se imprime sin caracteres de control y con sangría: no puede pasar por un mensaje del guion. Primero
#se borran y después se sustituye: al revés, lo borrado podría juntar otro.
clean() {
    LC_ALL=C tr -d '\000-\010\013-\037\177' | LC_ALL=C sed -e 's/\xc2[\x80-\x9f]/?/g' -e 's/^/  /'
}

is_app() {
    [ -f "$1/index.php" ] && [ -f "$1/$WRITABLE_LIST" ] && [ -f "$1/app/core/bootstrap.php" ]
}

#La carpeta en la que se está de verdad, dicha por el núcleo y no por la variable del intérprete.
here() {
    readlink /proc/self/cwd
}

#Una ruta como patrón de find -path que solo casa consigo misma. La deja en $PATTERN.
pattern() {
    PATTERN="${1//\\/\\\\}"
    PATTERN="${PATTERN//\*/\\*}"
    PATTERN="${PATTERN//\?/\\?}"
    PATTERN="${PATTERN//\[/\\[}"
}

is_inside() {
    local path="$1" folder
    shift
    for folder in "$@"; do
        case "$path/" in "$folder"/*) return 0 ;; esac
    done
    return 1
}

#Lo montado dentro del sitio o de la carpeta de claves, y las carpetas de otro volumen. También los montajes de la misma
#partición (bind), que find -xdev no distingue. $AWAY son los argumentos de find que lo dejan fuera.
MOUNTS=()
AWAY=()
add_mount() {
    if is_inside "$1" "${MOUNTS[@]}"; then return; fi
    MOUNTS+=("$1")
    pattern "$1"
    AWAY+=(! -path "$PATTERN" ! -path "$PATTERN/*")
}
load_mounts() {
    local site parent point device own
    site=$(here)
    parent="${site%/*}"
    while IFS=' ' read -r _ _ _ _ point _; do
        #Un cero más: sin él, %b toma por parte del número una cifra que venga detrás.
        printf -v point '%b' "${point//\\/\\0}"
        case "$point" in
            "$site"/*) add_mount "./${point#"$site"/}" ;;
            "$parent"/secure-keys | "$parent"/secure-keys/* | "$parent"/private | "$parent"/private/secure-keys | "$parent"/private/secure-keys/*) add_mount "../${point#"$parent"/}" ;;
        esac
    done < /proc/self/mountinfo
    own=$(stat -c %d .)
    while IFS=' ' read -r -d '' device point; do
        if [ "$device" != "$own" ]; then add_mount "$point"; fi
    done < <(find . -ignore_readdir_race -xdev -mindepth 1 -type d -printf '%D %p\0' 2>/dev/null)
}

#Lo que cambia de dueño: ni sockets ni dispositivos. De lo que no se puede mirar, find da cero nombres y dueño root.
OWNABLE=(-links +0 \( -type f -o -type d -o -type l \))

#════ El proceso del sitio: corre con el usuario del sitio ════════════════════════════════════════════════════════════

#──── Las dos listas ─────────────────────────────────────────────────────────────────────────────────────────────────

LIST=()
read_list() {
    local line
    LIST=()
    if [ ! -f "$1" ] || [ ! -r "$1" ]; then
        fail "falta $1, o $(id -un) no la puede leer: repóngala del paquete de la versión."
    fi
    while IFS= read -r line || [ -n "$line" ]; do
        line="${line#"${line%%[![:space:]]*}"}"
        line="${line%"${line##*[![:space:]]}"}"
        case "$line" in '' | '#'*) continue ;; esac
        LIST+=("$line")
    done < "$1"
}

#Si una entrada es relativa, sin «..», y todo lo que existe de ella es de verdad: ni ella ni las de por medio son un enlace.
is_valid_entry() {
    local entry="$1" kind="$2" path="" part parts=()
    case "/$entry/" in *//* | */../* | */./*) return 1 ;; esac
    case "$entry" in *[*?[\\]* | *[[:cntrl:]]*) return 1 ;; esac
    IFS=/ read -ra parts <<< "$entry"
    for part in "${parts[@]}"; do
        path="${path:+$path/}$part"
        if [ -L "./$path" ]; then return 1; fi
        if [ -e "./$path" ] && [ ! -d "./$path" ] && { [ "$path" != "$entry" ] || [ "$kind" = carpeta ] || [ ! -f "./$path" ]; }; then return 1; fi
    done
    return 0
}

check_list() {
    local file="$1" kind="$2" entry other
    for entry in "${LIST[@]}"; do
        if ! is_valid_entry "$entry" "$kind"; then
            fail "la entrada «$(printf '%q' "$entry")» de $file no vale: es una ruta relativa ($kind), sin «..», sin comodines y sin enlaces."
        fi
        for other in "${LIST[@]}"; do
            case "$other/" in "$entry"/?*) fail "la entrada «$(printf '%q' "$entry")» de $file no vale: contiene a otra, «$(printf '%q' "$other")»." ;; esac
        done
    done
}

WRITABLE=()
PRIVATE=()
CLOSE_ONLY=()
load_lists() {
    local entry other i
    read_list "$WRITABLE_LIST"
    check_list "$WRITABLE_LIST" carpeta
    WRITABLE=("${LIST[@]}")
    read_list "$PRIVATE_LIST"
    for i in "${!LIST[@]}"; do
        case "${LIST[$i]}" in "$ONLY_CLOSE"*) ;; *) continue ;; esac
        entry="${LIST[$i]#"$ONLY_CLOSE"}"
        LIST[i]="${entry#"${entry%%[![:space:]]*}"}"
        CLOSE_ONLY+=("${LIST[$i]}")
    done
    check_list "$PRIVATE_LIST" "carpeta o archivo"
    PRIVATE=("${LIST[@]}")
    for entry in "${PRIVATE[@]}"; do
        for other in "${WRITABLE[@]}"; do
            case "$other/" in "$entry"/?*) fail "«$(printf '%q' "$entry")», de $PRIVATE_LIST, contiene a «$(printf '%q' "$other")», de $WRITABLE_LIST: ponga en la privada las de dentro." ;; esac
        done
    done
}

#──── Los tramos: cada uno con sus permisos ──────────────────────────────────────────────────────────────────────────

#Tipos: keys y private (cerradas a los demás), limit (solo se cierra: su modo es el máximo, y de una carpeta solo se mira
#ella) y writable. Los que no existen también cuentan: nunca se tratan como generales.
STARTS=()
KINDS=()
DIR_MODES=()
FILE_MODES=()
add_section() {
    STARTS+=("$1")
    KINDS+=("$2")
    DIR_MODES+=("$3")
    FILE_MODES+=("$4")
}
build_sections() {
    local entry folder=0700 file=0600 limit=0600
    if [ "$ENVIRONMENT" = other ]; then limit=0640; fi
    if [ "$KEYS" != none ]; then
        if [ "$ENVIRONMENT" = same ]; then add_section "$KEYS_START" keys 0700 0600; else add_section "$KEYS_START" keys 2770 0640; fi
    fi
    for entry in "${PRIVATE[@]}"; do
        if [ "$ENVIRONMENT" = other ]; then
            folder=2750 file=0640
            if is_inside "$entry" "${WRITABLE[@]}"; then folder=2770 file=0660; fi
        fi
        if [ "$entry" = "$DATABASE_FILE" ]; then continue; fi
        if ! is_inside "$entry" "${CLOSE_ONLY[@]}"; then
            add_section "./$entry" private "$folder" "$file"
        elif [ -d "./$entry" ]; then
            add_section "./$entry" limit 0700 0700
        else
            add_section "./$entry" limit "$limit" "$limit"
        fi
    done
    #Lleva la contraseña de la base: aunque no esté en la lista, no se abre más de lo que esté.
    if ! is_inside "$DATABASE_FILE" "${PRIVATE[@]}"; then limit=0644; fi
    add_section "./$DATABASE_FILE" limit "$limit" "$limit"
    if [ "$ENVIRONMENT" = same ]; then return; fi
    for entry in "${WRITABLE[@]}"; do
        if ! is_inside "$entry" "${PRIVATE[@]}"; then add_section "./$entry" writable 2775 0664; fi
    done
}

#Los argumentos de find de un tramo (su número, o «general»: lo que no es de ninguno), en $SCOPE. Falla si no existe aquí.
#Con ellos, lo que le sobra antes de tocar grupos o abrir nada, en $EXCESS (para find -perm) y $CLOSING (el cambio que lo
#quita y no da nada a nadie); y lo que no está como debe, en $WRONG.
SCOPE=()
scope() {
    local start=general other
    if [ "$1" != general ]; then start="${STARTS[$1]}"; fi
    if [ "$start" = general ]; then
        SCOPE=(. -ignore_readdir_race -xdev)
        if [ "$ENVIRONMENT" = same ]; then SCOPE+=(-mindepth 1); fi
        SCOPE+=(! -name .git ! -path '*/.git/*')
        EXCESS=/022 CLOSING=go-w
        WRONG=(-type d ! -perm 0755)
    else
        if [ -L "$start" ] || [ ! -e "$start" ]; then return 1; fi
        SCOPE=("$start" -ignore_readdir_race -xdev)
        WRONG=(\( \( -type d ! -perm "${DIR_MODES[$1]}" \) -o \( -type f ! -perm "${FILE_MODES[$1]}" \) \))
        case "${KINDS[$1]} ${FILE_MODES[$1]}" in
            "limit 0700") EXCESS=/7077 CLOSING=a-st,go-rwx ;;
            "limit 0600") EXCESS=/7177 CLOSING=a-xst,go-rwx ;;
            "limit 0640") EXCESS=/7137 CLOSING=a-xst,g-w,o-rwx ;;
            "limit 0644") EXCESS=/7133 CLOSING=a-xst,go-w ;;
            writable*) EXCESS=/022 CLOSING=go-w ;;
            *) EXCESS=/027 CLOSING=g-w,o-rwx ;;
        esac
        if [ "${KINDS[$1]}" = limit ]; then
            SCOPE+=(-maxdepth 0)
            WRONG=(-perm "$EXCESS")
        fi
    fi
    SCOPE+=("${AWAY[@]}")
    for other in "${STARTS[@]}"; do
        if [ "$start" = general ] || is_inside "${other%/*}" "$start"; then SCOPE+=(! -path "$other" ! -path "$other/*"); fi
    done
    return 0
}

#Los tramos en los que hay algo que cambiar, y los que contienen a uno de ellos: uno que ya está bien no se cierra ni se
#vuelve a abrir. En $PENDING.
PENDING=()
load_pending() {
    local i j
    PENDING=()
    for i in "${!STARTS[@]}"; do
        scope "$i" || continue
        if [ -n "$(find "${SCOPE[@]}" \( \( "${OWNABLE[@]}" \( ! -uid "$OWNER" -o ! -gid "$GROUP" \) \) -o "${WRONG[@]}" \) -print -quit 2>&1)" ]; then PENDING+=("$i"); fi
    done
    for i in "${!STARTS[@]}"; do
        case " ${PENDING[*]} " in *" $i "*) continue ;; esac
        for j in "${PENDING[@]}"; do
            if is_inside "${STARTS[$j]}" "${STARTS[$i]}"; then
                PENDING+=("$i")
                break
            fi
        done
    done
}

#Los ejecutables que versiona el git del propio sitio: solo se comparan nombres, así que un enlace nunca se sigue.
EXECUTABLES=(-path ./permissions.sh)
load_executables() {
    local entry
    if [ "$USE_GIT" != 1 ] || ! command -v git >/dev/null || ! git -c core.fsmonitor=false rev-parse --is-inside-work-tree >/dev/null 2>&1; then
        return
    fi
    while IFS= read -r -d '' entry; do
        case "$entry" in
            100755\ *)
                pattern "${entry#*$'\t'}"
                EXECUTABLES+=(-o -path "./$PATTERN")
                ;;
        esac
    done < <(git -c core.fsmonitor=false ls-files -s -z -- . 2>/dev/null)
}

#Las utilidades de bin/ del repositorio: ../bin solo es nuestra con el guion de la raíz al lado.
UTILITIES=(-path ../bin/cli -o -path ../bin/package-css -o -path ../bin/phpstan -o -path ../bin/pieces-completion.zsh -o -path ../bin/pieces-completion.bash -o -path ../bin/node/copyDependencies.sh)
is_repository() {
    local site
    site=$(here)
    [ "${site##*/}" = src ] && [ -f ../permissions-and-property.sh ] && [ -d ../bin ] && [ ! -L ../bin ]
}

#──── Revisar: el plan, --check y la comprobación del final, con una sola idea de lo correcto ─────────────────────────

ISSUES=0
NOTES=0
UNSEEN=0
say() {
    if [ "$QUIET" = 0 ]; then printf '%s\n' "$1"; fi
}
#Cuenta y enseña lo que find encuentra. «change» es algo por cambiar; «note» se ajusta pero no es un fallo; «info» solo se dice.
collect() {
    local kind="$1" label="$2" found status path shown=0
    shift 2
    mapfile -d '' -t found < <(find "$@" -printf '%p\0' 2>/dev/null; printf '%s\0' "$?")
    status="${found[-1]}"
    unset 'found[-1]'
    if [ "$status" != 0 ]; then UNSEEN=1; fi
    if [ "${#found[@]}" = 0 ]; then return; fi
    case "$kind" in
        change) ISSUES=$((ISSUES + ${#found[@]})) ;;
        note) NOTES=$((NOTES + ${#found[@]})) ;;
    esac
    if [ "$QUIET" = 1 ]; then return; fi
    case "$kind" in
        note) label="Nota: $label" ;;
        info) label="Aviso: $label" ;;
    esac
    echo "- $label: ${#found[@]}"
    for path in "${found[@]}"; do
        if [ "$shown" = "$SHOW" ]; then
            echo "    … y $((${#found[@]} - shown)) más"
            break
        fi
        printf '    %q\n' "${path#./}"
        shown=$((shown + 1))
    done
}

review_missing() {
    local entry
    for entry in "${WRITABLE[@]}"; do
        if [ -d "./$entry" ] || is_inside "./$entry" "${MOUNTS[@]}"; then continue; fi
        ISSUES=$((ISSUES + 1))
        say "- Falta la carpeta $(printf '%q' "$entry"): se crea"
    done
    if [ "$KEYS_NEW" = 1 ] && [ ! -d "$KEYS_START" ] && ! is_inside "$KEYS_START" "${MOUNTS[@]}"; then
        ISSUES=$((ISSUES + 1))
        say "- No hay carpeta de claves: se crea ${KEYS_START#../}, al lado de la del sitio"
    fi
}

review_owners() {
    local uid names strangers=(! -uid 0 ! -uid "$OWNER")
    local wrong=("${OWNABLE[@]}" \( ! -uid "$OWNER" -o ! -gid "$GROUP" \))
    for uid in $WEB_UIDS; do strangers+=(! -uid "$uid"); done
    collect change "Dueño o grupo que cambian" . -ignore_readdir_race -xdev -mindepth 1 "${AWAY[@]}" "${wrong[@]}"
    if [ -n "$FOLDER_GID" ]; then
        collect change "Dueño o grupo de la carpeta del sitio" . -maxdepth 0 \( ! -uid "$OWNER" -o ! -gid "$FOLDER_GID" \)
    else
        collect change "Dueño de la carpeta del sitio" . -maxdepth 0 ! -uid "$OWNER"
    fi
    if [ "$KEYS" != none ] && [ -d "$KEYS_START" ]; then
        collect change "Dueño o grupo de la carpeta de claves" "$KEYS_START" -xdev "${AWAY[@]}" "${wrong[@]}"
    fi
    if [ "$QUIET" = 1 ]; then return; fi
    names=$(find . -ignore_readdir_race -xdev -mindepth 1 "${AWAY[@]}" "${OWNABLE[@]}" "${strangers[@]}" -printf '%u\n' 2>/dev/null | sort -u | head -n 5 | tr '\n' ' ')
    if [ -n "$names" ]; then
        collect info "no son del dueño, ni de la web, ni de root, sino de ${names% }, y pasan a ser de $(id -un)" . -ignore_readdir_race -xdev -mindepth 1 "${AWAY[@]}" "${OWNABLE[@]}" "${strangers[@]}"
    fi
}

review_sections() {
    local i start label kind extra
    for i in "${!STARTS[@]}"; do
        scope "$i" || continue
        #Escapado: el nombre sale de una lista del sitio, y no puede parecer una línea del guion.
        start=$(LC_ALL=C; printf '%q' "${STARTS[$i]#./}")
        case "${KINDS[$i]}" in
            keys) label="carpetas de claves" ;;
            private) label="carpetas privadas" ;;
            writable) label="carpetas escribibles" ;;
            limit)
                collect change "$start: solo se cierra; como mucho, ${FILE_MODES[$i]#0}" "${SCOPE[@]}" "${WRONG[@]}"
                #La web lo necesita, y abrirlo no es cosa del guion.
                if [ "$ENVIRONMENT" = other ] && [ -n "$(find "${SCOPE[@]}" -type f ! -perm -040)" ]; then
                    ISSUES=$((ISSUES + 1))
                    say "- $start: la web, que corre con otro usuario, no lo puede leer, y el guion no lo abre. Ábralo con la cuenta del sitio: ${AS_SITE}chmod 640 -- $(printf '%q' "$(here)/${STARTS[$i]#./}")$AS_SITE_END"
                fi
                continue
                ;;
        esac
        collect change "$start: $label que pasan a ${DIR_MODES[$i]#0}" "${SCOPE[@]}" -type d ! -perm "${DIR_MODES[$i]}"
        label="$start: archivos que pasan a ${FILE_MODES[$i]#0}"
        kind=change extra=()
        #Dentro de una carpeta ya cerrada, lo que le sobre a un archivo nuevo no lo alcanza nadie.
        if [ "${KINDS[$i]}" != writable ] && [ -n "$(find "${STARTS[$i]}" -maxdepth 0 -type d -perm "${DIR_MODES[$i]}" 2>/dev/null)" ]; then
            kind=note
            #A una clave que le falte un permiso no la lee la web: eso sí es un cambio.
            if [ "${KINDS[$i]}" = keys ]; then
                collect change "$label" "${SCOPE[@]}" -type f ! -perm "-${FILE_MODES[$i]}"
                extra=(-perm "-${FILE_MODES[$i]}")
            fi
        fi
        collect "$kind" "$label" "${SCOPE[@]}" -type f ! -perm "${FILE_MODES[$i]}" "${extra[@]}"
    done
}

review_general() {
    scope general
    if [ "$ENVIRONMENT" = same ]; then
        collect change "La carpeta del sitio pierde la escritura de grupo y de otros" . -maxdepth 0 -perm /022
    fi
    collect change "Carpetas que pasan a 755" "${SCOPE[@]}" -type d ! -perm 0755
    collect change "Archivos que pasan a 644" "${SCOPE[@]}" -type f ! -perm 0644 ! \( "${EXECUTABLES[@]}" \)
    collect change "Ejecutables que pasan a 755" "${SCOPE[@]}" -type f ! -perm 0755 \( "${EXECUTABLES[@]}" \)
    if [ "$QUIET" = 0 ]; then
        collect info "hoy no los pueden leer los demás usuarios del servidor y pasarán a poder" "${SCOPE[@]}" \( \( -type f ! -perm -004 \) -o \( -type d ! -perm -005 \) \)
        collect info "dejan de ser ejecutables" "${SCOPE[@]}" -type f -perm /111 ! \( "${EXECUTABLES[@]}" \)
    fi
    if is_repository; then
        collect change "Utilidades de bin/ que pasan a 744" ../bin -xdev -maxdepth 2 -type f -uid "$OWNER" ! -perm 0744 \( "${UTILITIES[@]}" \)
    fi
}

#Un permiso extendido (ACL) deja entrar en lo privado a otro usuario aunque el modo diga que no. Los que no dan nada, o se los
#dan al dueño o a la web, no cuentan. Quien no entra en la carpeta no llega a lo de dentro: eso solo se avisa.
review_acl() {
    local i allowed="user:$OWNER:|group:$GROUP:" uid
    for uid in $WEB_UIDS; do allowed="$allowed|user:$uid:"; done
    for i in "${!STARTS[@]}"; do
        if [ "${KINDS[$i]}" = writable ] || ! scope "$i"; then continue; fi
        if ! command -v getfacl >/dev/null; then
            #El signo + de ls dice que los hay. Con la web y el dueño iguales, el modo que queda los anula.
            if [ "$ENVIRONMENT" = other ] && [ "$(ls -ld -- "${STARTS[$i]}" | cut -c11)" = + ]; then
                ISSUES=$((ISSUES + 1))
                say "- $(printf '%q' "${STARTS[$i]#./}") tiene permisos extendidos (ACL), y sin getfacl no se sabe a quién dejan entrar: instale el paquete acl y vuelva a lanzarlo"
            fi
            continue
        fi
        if getfacl -P -p -s -n -- "${STARTS[$i]}" 2>/dev/null | grep -E '^(user|group):[0-9]+:' | grep -vE "^($allowed)|:---|#effective:---" | grep -q .; then
            ISSUES=$((ISSUES + 1))
            say "- Hay permisos extendidos (ACL) que dejan entrar a otro usuario en $(printf '%q' "${STARTS[$i]#./}"). El guion no los quita: mírelos con getfacl y quítelos con setfacl -bR"
        elif getfacl -R -P -p -s -n -- "${STARTS[$i]}" 2>/dev/null | grep -E '^(default:)?(user|group):[0-9]+:' | grep -vE "^(default:)?($allowed)|:---|#effective:---" | grep -q .; then
            say "- Aviso: dentro de $(printf '%q' "${STARTS[$i]#./}") hay permisos extendidos (ACL) para otro usuario. Con la carpeta cerrada como la deja el guion no llega a ellos, salvo que esté en el grupo de la web"
        fi
    done
}

site_review() {
    local point
    if [ "${#PRIVATE[@]}" = 0 ]; then say "- Aviso: $PRIVATE_LIST está vacía: registros, respaldos y demás quedan legibles para los demás usuarios del servidor"; fi
    review_missing
    review_owners
    review_sections
    review_general
    review_acl
    for point in "${MOUNTS[@]}"; do
        #Con las claves en la raíz, private/ no es cosa del sitio.
        case "$KEYS $point" in "root ../private"*) continue ;; esac
        ISSUES=$((ISSUES + 1))
        say "- $(printf '%q' "${point#./}") está montado, o en otro volumen: no se toca. Ajústelo donde esté su contenido"
    done
    if [ "$UNSEEN" = 1 ]; then
        ISSUES=$((ISSUES + 1))
        say "- Hay carpetas en las que $(id -un) no puede entrar todavía: lo que contienen también se revisa y se ajusta, pero no sale en este plan"
    fi
    if [ "$ISSUES" != 0 ]; then return 3; fi
    if [ "$NOTES" != 0 ]; then return 5; fi
    return 0
}

#──── Cerrar, y después ajustar ──────────────────────────────────────────────────────────────────────────────────────

#Antes de cambiar grupos y de abrir nada: lo privado, sin acceso de otros; y ninguna carpeta en la que otro pueda escribir.
site_close() {
    local i left folder failed=0 sealed=() open=()
    #Una carpeta del dueño en la que él mismo no puede entrar no deja llegar a lo de dentro.
    for folder in . "$KEYS_START"; do
        [ ! -d "$folder" ] || find "$folder" -ignore_readdir_race -xdev ! -path . "${AWAY[@]}" -type d -uid "$OWNER" ! -perm -700 ! \( \( -name .git -o -path '*/.git/*' \) -perm -500 \) -execdir chmod u+rwx -- {} \; 2>/dev/null
    done
    check_keyring "$KEYS_START"
    load_pending
    for i in "${PENDING[@]}"; do
        if [ "${KINDS[$i]}" != writable ]; then sealed+=("$i"); else open+=("$i"); fi
    done
    for i in "${sealed[@]}" general "${open[@]}"; do
        scope "$i" || continue
        find "${SCOPE[@]}" -type d -uid "$OWNER" -perm "$EXCESS" -execdir chmod "$CLOSING" -- {} \; 2>/dev/null
        case " ${sealed[*]} " in *" $i "*) ;; *) continue ;; esac
        find "${SCOPE[@]}" -type f -uid "$OWNER" -perm "$EXCESS" -execdir chmod "$CLOSING" -- {} + 2>/dev/null
        left=$(find "${SCOPE[@]}" \( -type d -o -type f \) \( ! -uid "$OWNER" -o -perm "$EXCESS" \) -print -quit 2>&1)
        if [ -n "$left" ]; then
            printf 'Algo privado quedó sin cerrar: %q\n' "${left#./}"
            #Los demás tramos se cierran igual.
            failed=4
        fi
    done
    if [ "$ENVIRONMENT" = same ] && [ -n "$(find . -maxdepth 0 -perm /022 -print)" ]; then
        chmod go-w -- . || fail "no se pudo quitar la escritura de otros en la carpeta del sitio."
    fi
    return "$failed"
}

#Con una carpeta en la que otro pueda escribir, un cambio de modo podría caer en un archivo que no es: se para antes.
all_closed() {
    local i open
    load_pending
    for i in general "${PENDING[@]}"; do
        scope "$i" || continue
        open=$(find "${SCOPE[@]}" \( \( -type d \( ! -uid "$OWNER" -o -perm "$EXCESS" \) \) -o \( -type f ! -uid "$OWNER" \) \) -print -quit 2>&1)
        if [ -n "$open" ]; then
            printf 'Algo quedó sin cerrar o de otro dueño: %q\n' "${open#./}"
            return 1
        fi
    done
    return 0
}

#Nivel a nivel, y cada uno cerrado: ninguno puede ser un enlace ni estar en lo montado. El modo definitivo se lo da su tramo.
make_folder() {
    local path="" part parts=()
    IFS=/ read -ra parts <<< "$1"
    for part in "${parts[@]}"; do
        path="${path:+$path/}$part"
        if [ -L "./$path" ]; then fail "«$(printf '%q' "$path")» es un enlace: no se crea nada a través de él."; fi
        if is_inside "./$path" "${MOUNTS[@]}"; then return; fi
        if [ -d "./$path" ]; then continue; fi
        { mkdir -m 0700 -- "./$path" && chgrp -h -- "$GROUP" "./$path"; } || fail "no se pudo crear la carpeta $(printf '%q' "$path")."
    done
}

make_missing() {
    local entry
    for entry in "${WRITABLE[@]}"; do make_folder "$entry"; done
    if [ "$KEYS_NEW" != 1 ] || [ -d "$KEYS_START" ] || is_inside "$KEYS_START" "${MOUNTS[@]}"; then return; fi
    if [ "$KEYS" = private ]; then
        #Como la deja HestiaCP: del dueño, y los demás la atraviesan sin ver lo que hay.
        [ -d ../private ] || mkdir -m 0751 -- ../private || fail "no se pudo crear la carpeta private."
        if [ -L ../private ]; then fail "private es un enlace: no se crea nada a través de él."; fi
    fi
    { mkdir -m 0700 -- "$KEYS_START" && chgrp -h -- "$GROUP" "$KEYS_START"; } || fail "no se pudo crear la carpeta de claves."
}

#Los archivos y después las carpetas, de dentro afuera: nada se abre mientras contenga algo sin ajustar.
site_apply() {
    local i
    all_closed || return 4
    make_missing
    #Otra vez: lo que haya aparecido mientras tanto puede estar en un tramo que estaba bien y sigue abierto a la web.
    all_closed || return 4
    #Lo que solo se cierra («limit») ya quedó en su sitio.
    for i in "${PENDING[@]}"; do
        if [ "${KINDS[$i]}" = limit ] || ! scope "$i"; then continue; fi
        find "${SCOPE[@]}" -type f ! -perm "${FILE_MODES[$i]}" -execdir chmod "${FILE_MODES[$i]}" -- {} +
    done
    scope general
    find "${SCOPE[@]}" -type f ! -perm 0644 ! \( "${EXECUTABLES[@]}" \) -execdir chmod 0644 -- {} +
    find "${SCOPE[@]}" -type f ! -perm 0755 \( "${EXECUTABLES[@]}" \) -execdir chmod 0755 -- {} +
    if is_repository; then
        find ../bin -xdev -maxdepth 2 -type f -uid "$OWNER" ! -perm 0744 \( "${UTILITIES[@]}" \) -execdir chmod 0744 -- {} +
    fi
    #Cinco cifras: con tres o cuatro, chmod no quita el setgid de una carpeta.
    for i in "${PENDING[@]}"; do
        if [ "${KINDS[$i]}" = limit ] || ! scope "$i"; then continue; fi
        find "${SCOPE[@]}" -depth -type d ! -perm "${DIR_MODES[$i]}" -execdir chmod "0${DIR_MODES[$i]}" -- {} \;
    done
    scope general
    find "${SCOPE[@]}" -depth -type d ! -perm 0755 -execdir chmod 00755 -- {} \;
    return 0
}

#──── Antes de empezar: lo que para el guion y lo que solo el sitio sabe ──────────────────────────────────────────────

#La marca que deja la web: solo salen de aquí dos números y una fecha, que quien la pide vuelve a validar.
mark_facts() {
    local content written epoch now uid gid
    if [ -L "$WEB_MARK" ] || [ ! -e "$WEB_MARK" ]; then echo "dato:marca=none"; return; fi
    if [ ! -f "$WEB_MARK" ] || [ ! -r "$WEB_MARK" ]; then echo "dato:marca=bad"; return; fi
    content=$(head -c 4097 -- "$WEB_MARK" | tr -d '\000')
    if [ "${#content}" -gt 4096 ]; then echo "dato:marca=bad"; return; fi
    [[ "$content" =~ \"uid\":[[:space:]]*([0-9]{1,10})[,[:space:]\}] ]] && uid=$((10#${BASH_REMATCH[1]}))
    [[ "$content" =~ \"gid\":[[:space:]]*([0-9]{1,10})[,[:space:]\}] ]] && gid=$((10#${BASH_REMATCH[1]}))
    [[ "$content" =~ \"writtenAt\":[[:space:]]*\"([0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}[+-][0-9]{2}:[0-9]{2})\" ]] && written="${BASH_REMATCH[1]}"
    epoch=""
    if [ -n "${written:-}" ]; then epoch=$(date -d "$written" +%s 2>/dev/null); fi
    if [ -z "${uid:-}" ] || [ -z "${gid:-}" ] || [ -z "$epoch" ]; then echo "dato:marca=bad"; return; fi
    now=$(date +%s)
    if [ "$epoch" -gt $((now + 60)) ] || [ $((now - epoch)) -gt "$MARK_TRUST_SECONDS" ]; then echo "dato:marca=old"; return; fi
    echo "dato:marca=$uid,$gid,$epoch"
}

#La carpeta de claves y bin/ se ajustan por su nombre dentro de la contenedora: nadie más puede cambiarlo.
check_parents() {
    local parent="$1" folder
    for folder in .. ../bin ../bin/node ../private; do
        case "$folder" in
            ../bin*) is_repository || continue ;;
            ../private) [ -e ../private/secure-keys ] || continue ;;
        esac
        if [ "$folder" = ../private ] && [ -L ../private ]; then fail "$parent/private $PRIVATE_LINK_TEXT"; fi
        if [ "$folder" != .. ] && [ "$folder" != ../private ] && { [ -L "$folder" ] || [ ! -e "$folder" ]; }; then continue; fi
        if [ -z "$(find "$folder" -maxdepth 0 -type d \( -uid "$OWNER" -o -uid 0 \) ! -perm /022 -print 2>/dev/null)" ]; then
            fail "$parent${folder#..} tiene que ser una carpeta del dueño del sitio o de root, sin escritura para el grupo ni para otros. Corríjalo con la cuenta de su dueño (chmod go-w)."
        fi
    done
}

check_hard_links() {
    local folder found
    for folder in "${WRITABLE[@]}" "${PRIVATE[@]}"; do
        [ -e "$folder" ] || continue
        found=$(find "./$folder" -xdev "${AWAY[@]}" -type f -links +1 -print -quit 2>/dev/null)
        if [ -n "$found" ]; then fail "$(printf '%q' "$found") tiene más de un nombre (enlace duro): deje uno solo, o copie el archivo."; fi
    done
    found=$(find . -xdev "${AWAY[@]}" ! -type d -links +1 ! -uid "$OWNER" -print -quit 2>/dev/null)
    if [ -n "$found" ]; then fail "$(printf '%q' "$found") es de otro usuario y tiene más de un nombre (enlace duro): quítelo, o copie el archivo."; fi
}

check_keyring() {
    if [ -L "$1/app-key.json" ] || { [ -e "$1/app-key.json" ] && [ ! -f "$1/app-key.json" ]; } || [ -n "$(find "$1" -xdev ! -type d -links +1 -print -quit 2>/dev/null)" ]; then
        fail "en la carpeta de claves, ${1#../}, hay un enlace en lugar del llavero o de una clave: ponga el archivo real, con un solo nombre."
    fi
}

#Las dos que mira AppKeyring::directory(), en su orden.
keys_facts() {
    local parent="$1" name found used=""
    for name in root private; do
        found="$parent/secure-keys"
        if [ "$name" = private ]; then found="$parent/private/secure-keys"; fi
        if [ ! -e "$found" ] && [ ! -L "$found" ]; then continue; fi
        if [ ! -d "$found" ] || [ "$(realpath -e -- "$found" 2>/dev/null)" != "$found" ]; then
            fail "$found tiene que ser una carpeta de verdad, no un enlace ni un archivo."
        fi
        check_keyring "$found"
        if [ -n "$used" ]; then
            fail "hay dos carpetas de claves, $parent/secure-keys y $found, y tiene que quedar una. La aplicación usa la primera, salvo que open_basedir no se la deje ver a PHP: entonces, la segunda. La Salud de la instalación dice cuál usa. Guarde una copia de las dos antes de quitar la otra."
        fi
        used="$name"
    done
    echo "dato:claves=${used:-new}"
    if [ -L ../private ] || { [ -e ../private ] && [ ! -d ../private ]; }; then echo "dato:enlace=1"; fi
    if [ -n "$(find ../private -maxdepth 0 -type d -uid "$OWNER" -perm -300 ! -perm /022 -print 2>/dev/null)" ] || { [ ! -e ../private ] && [ ! -L ../private ] && [ -w .. ]; }; then echo "dato:privada=1"; fi
    if [ -w .. ]; then echo "dato:raiz=1"; fi
}

site_facts() {
    local parent
    parent=$(here)
    parent="${parent%/*}"
    check_parents "$parent"
    load_lists
    check_hard_links
    keys_facts "$parent"
    #Si en app/cache solo escribe el dueño, una web con otro usuario no puede haber dejado su marca.
    if [ -n "$(find ./app/cache -maxdepth 0 -type d \( ! -uid "$OWNER" -o -perm /022 \) -print 2>/dev/null)" ]; then echo "dato:cache=1"; fi
    mark_facts
}

#Recibe por el entorno OWNER, GROUP, FOLDER_GID, ENVIRONMENT, KEYS, KEYS_NEW, WEB_UIDS, USE_GIT, AS_SITE,
#AS_SITE_END, SHOW y TOUCHED: los pone site().
site_main() {
    #El guion llega por la entrada estándar: que ninguna orden se la lea.
    exec </dev/null
    umask 077
    if [ "$(id -u)" != "$OWNER" ] || [ "$OWNER" = 0 ]; then fail "el proceso del sitio no corre con el usuario del sitio."; fi
    #Las rutas por ../ solo valen si el sitio está donde se dijo.
    [ -f "$WRITABLE_LIST" ] || fail "$(here) no es una instalación de PiecesPHP que $(id -un) pueda leer."
    load_mounts
    KEYS_START="../private/secure-keys"
    if [ "$KEYS" = root ]; then KEYS_START="../secure-keys"; fi
    if [ "$1" = facts ]; then
        site_facts
        return
    fi
    QUIET=0
    if [ "$SHOW" = 0 ]; then QUIET=1; fi
    load_lists
    build_sections
    load_executables
    case "$1" in
        review) site_review ;;
        close) site_close ;;
        apply) site_apply ;;
        *) return 1 ;;
    esac
}

#════ Quien lo lanza ══════════════════════════════════════════════════════════════════════════════════════════════════

#──── Hablar con el proceso del sitio ────────────────────────────────────────────────────────────────────────────────

#Root le pasa el código ya abierto: el sitio no puede leer /root, y en el sitio no se escribe nada. Lleva los grupos del
#propio usuario, que en algunos servidores son los que lo separan de las demás cuentas.
site() {
    local prefix=() groups
    if [ "$OPERATOR" = 0 ]; then
        prefix=(setsid -w setpriv --reuid="$OWNER" --regid="$OWNER_GID")
        if [ "$ENVIRONMENT" = other ]; then
            groups="$OWNER_GROUPS $GROUP"
            prefix+=(--groups="${groups// /,}")
        else
            prefix+=(--init-groups)
        fi
        prefix+=(--inh-caps=-all --bounding-set=-all --no-new-privs --pdeathsig=KILL)
    fi
    "${prefix[@]}" env -i PATH="$SAFE_PATH" LC_ALL=C.UTF-8 OWNER="$OWNER" GROUP="$GROUP" FOLDER_GID="$FOLDER_GID" ENVIRONMENT="$ENVIRONMENT" \
        KEYS="$KEYS" KEYS_NEW="$KEYS_NEW" WEB_UIDS="$WEB_UIDS" USE_GIT="$USE_GIT" AS_SITE="$AS_SITE" AS_SITE_END="$AS_SITE_END" SHOW="$2" TOUCHED="$TOUCHED" bash -s -- --site-process "$1" < "$SCRIPT_PATH" 2>&1
}

site_shown() {
    site "$1" "$2" | clean
    return "${PIPESTATUS[0]}"
}

#──── Los dueños: primero el usuario y, con todo ya cerrado, el grupo ────────────────────────────────────────────────

#Los argumentos de find que lo hacen desde «.». Baja por descriptor y sin seguir enlaces: nunca se da a chown una ruta que
#otro pueda cambiar por el camino.
owning() {
    OWNING=("${OWNABLE[@]}" ! -uid "$OWNER" \( -type d -o -links 1 \) -execdir chown -h -- "$OWNER" {} +)
    if [ "$1" = group ]; then OWNING=("${OWNABLE[@]}" -uid "$OWNER" ! -gid "$GROUP" -execdir chown -h -- ":$GROUP" {} +); fi
}

#Lo que corre root para cambiar dueños: un find en una vista del sitio que no tiene nada de lo montado dentro, ni ahora ni si
#llega mientras tanto. Mirar los montajes antes no basta: el sitio puede mover una carpeta que contenga uno. La vista vive en un
#espacio de montajes propio, detrás de una carpeta que solo es de root, y desaparece con él. Con $1, los dueños que se admiten en
#la carpeta; $2, vacío para el sitio o el camino de la de claves desde la contenedora; $3, la contenedora, que tiene que ser la
#del principio; lo demás, los argumentos de find.
IN_VIEW='
    uids=$1 inside=$2 parent=$3
    shift 3
    if [ -n "$inside" ]; then
        cd -P .. && [ "$(readlink /proc/self/cwd)" = "$parent" ] || { echo "El sitio ya no está en $parent."; exit 1; }
    fi
    folder=$(stat -c %d:%i .)
    mount -t tmpfs -o mode=0700,nosuid,nodev,noexec,size=64k tmpfs /root && mkdir /root/vista && mount --no-canonicalize --bind . /root/vista && cd /root/vista || exit 1
    if [ "$(stat -c %d:%i .)" != "$folder" ]; then echo "La vista del sitio no es la del sitio."; exit 1; fi
    if [ -n "$inside" ]; then
        #/root puede ser un enlace: se compara con la ruta que dice el núcleo.
        view=$(readlink /proc/self/cwd)
        #Si no está, es que private/ está montada: no se toca, y la revisión lo dice.
        if [ ! -e "$inside" ] && [ ! -L "$inside" ]; then exit 0; fi
        cd -P -- "$inside" 2>/dev/null && [ "$(readlink /proc/self/cwd)" = "$view/$inside" ] || { echo "$inside ya no es la carpeta de claves del sitio."; exit 1; }
    fi
    uid=$(stat -c %u .)
    case " $uids " in *" ${uid:--} "*) ;; *) echo "${inside:-La carpeta del sitio} ha cambiado de dueño mientras tanto."; exit 1 ;; esac
    exec find . -ignore_readdir_race -xdev "$@"
'
in_view() {
    "${ELEVATE[@]}" unshare --mount --propagation private bash -c "$IN_VIEW" bash "$@"
}

#Si este sistema deja hacer la vista: un contenedor puede no dejar. Lo que diga al fallar, en $VIEW_ERROR.
NO_VIEW="este sistema, o la cuenta, no deja ver el sitio sin lo que tenga montado (unshare y mount, del paquete util-linux), y sin eso no es seguro. Si es un contenedor, láncelo desde fuera."
can_view() {
    VIEW_ERROR=$(in_view "$(stat -c %u .)" "" "" -maxdepth 0 -printf '' 2>&1)
}

own_folder() {
    if [ "$1" = user ]; then
        [ "$(stat -c %u .)" = "$OWNER" ] || "${ELEVATE[@]}" chown -h -- "$OWNER" .
        return
    fi
    if [ -n "$(find . -maxdepth 0 -perm /022 -print)" ]; then
        echo "La carpeta del sitio sigue con escritura para otros."
        return 1
    fi
    [ -z "$FOLDER_GID" ] || [ "$(stat -c %g .)" = "$FOLDER_GID" ] || "${ELEVATE[@]}" chown -h -- ":$FOLDER_GID" .
}

#Sin elevar, lo hace el propio dueño del sitio, que solo puede cambiar el grupo de lo suyo: no hace falta la vista.
change_owners() {
    local parent="${APP%/*}" keys mount inside=()
    keys="${KEYS_PATH#"$parent"/}"
    if [ "$KEYS" = none ] || [ ! -e "../$keys" ] || is_inside "../$keys" "${MOUNTS[@]}"; then keys=""; fi
    for mount in "${MOUNTS[@]}"; do
        case "$mount" in "../${keys:-/}"/*) pattern "./${mount#"../$keys"/}"; inside+=(! -path "$PATTERN" ! -path "$PATTERN/*") ;; esac
    done
    owning "$1"
    {
        own_folder "$1" && if [ "$ELEVATED" = 1 ]; then
            in_view "$OWNER" "" "" -mindepth 1 "${AWAY[@]}" "${OWNING[@]}" && { [ -z "$keys" ] || in_view "$OWNER $WEB_UIDS" "$keys" "${parent:-/}" "${inside[@]}" "${OWNING[@]}"; }
        else
            "${ELEVATE[@]}" find . ${keys:+"../$keys"} -ignore_readdir_race -xdev ! -path . "${AWAY[@]}" "${OWNING[@]}"
        fi
    } 2>&1 | clean >&2
    return "${PIPESTATUS[0]}"
}

member_of() {
    case " $OWNER_GROUPS " in *" $1 "*) return 0 ;; esac
    return 1
}

#Si hay algo con otro dueño o grupo, fuera de lo montado; con «elevated», solo lo que el dueño del sitio no puede arreglar.
wrong_owners() {
    local folder wrong=(\( ! -uid "$OWNER" -o ! -gid "$GROUP" \))
    if [ "$1" = elevated ] && member_of "$GROUP"; then wrong=(! -uid "$OWNER"); fi
    for folder in . "../${KEYS_PATH#"${APP%/*}"/}"; do
        [ -d "$folder" ] || continue
        if [ -n "$(find "$folder" -ignore_readdir_race -xdev ! -path . "${AWAY[@]}" "${OWNABLE[@]}" "${wrong[@]}" -print -quit 2>/dev/null)" ]; then return 0; fi
    done
    if [ "$(stat -c %u .)" != "$OWNER" ]; then return 0; fi
    if [ -z "$FOLDER_GID" ] || [ "$(stat -c %g .)" = "$FOLDER_GID" ]; then return 1; fi
    [ "$1" != elevated ] || ! member_of "$FOLDER_GID"
}

#──── Lo que se comprueba y lo que se dice ───────────────────────────────────────────────────────────────────────────

#Cómo se lanza como root. El guion del sitio no se copia: quien controle el sitio pudo cambiarlo.
root_order() {
    echo "Como root, con el paquete de la versión descomprimido fuera del sitio (<carpeta> es donde lo descomprimió):" >&2
    echo "  chown -R root:root /root/<carpeta> && chmod -R go-w /root/<carpeta>" >&2
    printf '  bash /root/<carpeta>/permissions-and-property.sh %q%s\n' "$1" "${2:-}" >&2
    echo "Si el paquete solo trae src/, el guion es /root/<carpeta>/src/permissions.sh: es el mismo." >&2
    echo "No use el guion del sitio ni una copia suya: quien controle el sitio pudo cambiarlo." >&2
}

#Root solo ejecuta un guion que nadie más pueda cambiar, ni él ni ninguna carpeta hasta él.
require_root_owned_script() {
    local path="$SCRIPT_PATH" mode
    while :; do
        mode=$(stat -c '%u %a' -- "$path" 2>/dev/null)
        if [ "${mode%% *}" != 0 ] || [ $((8#${mode##* } & 8#22)) != 0 ]; then
            echo "Error: como root, este guion solo se lanza desde un sitio que nadie más pueda cambiar, y $path no lo es. No se ha cambiado nada." >&2
            root_order "$1"
            exit 1
        fi
        [ "$path" != / ] || break
        path=$(dirname -- "$path")
    done
}

account() {
    getent passwd "$1" | cut -d: -f"$2"
}

group_name() {
    getent group "$1" | cut -d: -f1
}

#──── Los pasos, en su orden ─────────────────────────────────────────────────────────────────────────────────────────

read_arguments() {
    local argument
    TARGET="" USER_OPTION="" WEB_GROUP="" SAME_USER=0 CHECK=0 YES=0
    for argument in "$@"; do
        case "$argument" in
            --help | -h) usage; exit 0 ;;
            --check) CHECK=1 ;;
            --yes) YES=1 ;;
            --same-user) SAME_USER=1 ;;
            --web-group=?*) WEB_GROUP="${argument#*=}" ;;
            --user=?*) USER_OPTION="${argument#*=}" ;;
            -*) fail "no se entiende la opción «$argument» (--help dice cuáles hay)." 2 ;;
            *)
                if [ -n "$TARGET" ] || [ -z "$argument" ]; then fail "se indica una sola ruta (--help)." 2; fi
                TARGET="$argument"
                ;;
        esac
    done
    if [ "$SAME_USER" = 1 ] && [ -n "$WEB_GROUP" ]; then fail "--same-user y --web-group no van juntas." 2; fi
}

check_tools() {
    if [ "${BASH_VERSINFO[0]}" -lt 4 ] || { [ "${BASH_VERSINFO[0]}" = 4 ] && [ "${BASH_VERSINFO[1]}" -lt 4 ]; }; then fail "hace falta bash 4.4 o posterior."; fi
    if [ -z "$SCRIPT_SOURCE" ]; then fail "ejecute este guion por su ruta (bash <ruta>), no por la entrada estándar."; fi
    SCRIPT_PATH=$(readlink -f -- "$SCRIPT_SOURCE")
    if [ ! -f "$SCRIPT_PATH" ]; then fail "no se pudo resolver la ruta del guion."; fi
    #Sin esta protección del sistema, otro usuario podría poner en el sitio un nombre de un archivo ajeno.
    if [ "$(cat /proc/sys/fs/protected_hardlinks 2>/dev/null)" != 1 ]; then
        fail "el sistema no tiene activado fs.protected_hardlinks. Actívelo (sysctl fs.protected_hardlinks=1) y vuelva a lanzarlo."
    fi
    (cd / && find . -maxdepth 0 -printf '') 2>/dev/null || fail "hace falta el find de GNU."
    if [ "$OPERATOR" = 0 ] && ! { command -v setpriv && command -v setsid; } >/dev/null; then
        fail "hacen falta setpriv y setsid (paquete util-linux)."
    fi
    if [ "$OPERATOR" = 0 ] && ! setpriv --help 2>/dev/null | grep -q -- --pdeathsig; then fail "hace falta util-linux 2.33 o posterior."; fi
}

#Deja el sitio en $APP y entra en él: desde aquí se trabaja con «.», que ya no puede ser otra carpeta.
enter_site() {
    local own
    own=$(dirname -- "$SCRIPT_PATH")
    if [ -z "$TARGET" ]; then
        if [ "$OPERATOR" = 0 ]; then
            if ! is_app "$own"; then own="/ruta/del/sitio"; fi
            require_root_owned_script "$own"
            fail "como root hay que indicar la ruta del sitio (bash $SCRIPT_PATH <ruta>)."
        fi
        TARGET="$own"
        if ! is_app "$TARGET" && ! is_app "$TARGET/src"; then
            fail "$TARGET no es una instalación de PiecesPHP: indique la ruta del sitio (bash $SCRIPT_PATH <ruta>)."
        fi
    fi
    if [ "$OPERATOR" = 0 ]; then
        #Sin resolver los enlaces: root dice a dónde va y, al llegar, comprueba que es ahí.
        APP=$(realpath -s -m -- "$TARGET")
    else
        APP=$(realpath -e -- "$TARGET" 2>/dev/null) || fail "no existe $TARGET."
    fi
    if ! is_app "$APP"; then APP="${APP%/}/src"; fi
    is_app "$APP" || fail "$TARGET no es una instalación de PiecesPHP."
    if [ "$OPERATOR" = 0 ]; then require_root_owned_script "$APP"; fi
    cd -P -- "$APP" 2>/dev/null || fail "no se puede entrar en $APP."
    if [ "$(here)" != "$APP" ]; then
        fail "$APP pasa por un enlace. Si el sitio es $(printf '%q' "$(here)"), lance el guion con esa ruta."
    fi
    load_mounts
}

find_owner() {
    FOLDER_UID=$(stat -c %u .)
    OWNER="$FOLDER_UID"
    if [ -n "$USER_OPTION" ]; then
        OWNER=$(account "$USER_OPTION" 3)
        [ -n "$OWNER" ] || fail "no existe el usuario $USER_OPTION."
        if [ "$FOLDER_UID" != 0 ] && [ "$FOLDER_UID" != "$OWNER" ]; then
            fail "la carpeta del sitio es de $(stat -c %U .), no de $USER_OPTION: --user solo sirve si es de root."
        fi
    fi
    if [ "$OWNER" = 0 ]; then fail "la carpeta del sitio es de root, y el dueño no puede ser root: diga quién con --user=<usuario>."; fi
    OWNER_NAME=$(account "$OWNER" 1)
    OWNER_GID=$(account "$OWNER" 4)
    if [ -z "$OWNER_NAME" ]; then fail "el dueño del sitio es el usuario n.º $OWNER, que no existe en este equipo."; fi
    if [ "$OWNER_GID" = 0 ]; then fail "el grupo de $OWNER_NAME es el de root: el sitio no puede quedar con ese grupo."; fi
    if [ "$OPERATOR" = 0 ]; then OWNER_GROUPS=$(id -G -- "$OWNER_NAME"); else OWNER_GROUPS=$(id -G); fi
    AS_SITE="" AS_SITE_END=""
    if [ "$OPERATOR" = 0 ]; then
        #Lo que root lance con la cuenta del sitio, sin su terminal: con ella, el sitio podría leerla o escribir en ella.
        AS_SITE="setsid -w runuser -u $OWNER_NAME -- " AS_SITE_END=" </dev/null 2>&1 | cat"
        return
    fi
    if [ "$OPERATOR" != "$OWNER" ]; then
        fail "este guion lo lanza el dueño del sitio ($OWNER_NAME) o root, no $(id -un)."
    fi
    if [ "$FOLDER_UID" != "$OWNER" ]; then
        echo "Error: la carpeta del sitio es de root: solo root puede dársela a $OWNER_NAME. No se ha cambiado nada." >&2
        root_order "$APP" " --user=$OWNER_NAME"
        exit 1
    fi
}

#Lo que dice el sitio: líneas con forma fija, que se validan; lo demás solo se enseña.
ask_site() {
    local facts status line
    GROUP="$OWNER_GID" FOLDER_GID="" ENVIRONMENT=same KEYS=none KEYS_NEW=0 WEB_UIDS=""
    MARK="" MARK_UID="" MARK_GID="" MARK_TIME="" KEYS_FOUND="" PRIVATE_OK=0 PRIVATE_LINK=0 ROOT_OK=0 CACHE_OPEN=0
    facts=$(site facts 5 | head -c 65536 | LC_ALL=C tr -d '\000'; exit "${PIPESTATUS[0]}")
    status=$?
    while IFS= read -r line; do
        case "$line" in
            dato:marca=*) MARK="${line#*=}" ;;
            dato:claves=root | dato:claves=private | dato:claves=new) KEYS_FOUND="${line#*=}" ;;
            dato:privada=1) PRIVATE_OK=1 ;;
            dato:enlace=1) PRIVATE_LINK=1 ;;
            dato:raiz=1) ROOT_OK=1 ;;
            dato:cache=1) CACHE_OPEN=1 ;;
        esac
    done <<< "$facts"
    if [ "$status" != 0 ] || [ -z "$MARK" ] || [ -z "$KEYS_FOUND" ]; then
        printf '%s\n' "$facts" | clean >&2
        fail "el sitio no se puede ajustar por lo que se dice arriba."
    fi
    if [[ "$MARK" =~ ^([0-9]{1,10}),([0-9]{1,10}),([0-9]{1,10})$ ]]; then
        MARK_UID=$((10#${BASH_REMATCH[1]})) MARK_GID=$((10#${BASH_REMATCH[2]})) MARK_TIME=$((10#${BASH_REMATCH[3]}))
    fi
}

no_mark() {
    local why
    case "$MARK" in
        none) why="La web todavía no ha dejado su marca" ;;
        old) why="La marca de la web tiene más de 48 horas o una fecha futura" ;;
        *) why="La marca de la web no se entiende" ;;
    esac
    if [ "$CACHE_OPEN" = 0 ]; then
        fail "falta decir con qué usuario corre la web: --web-group=www-data (o el grupo que tenga) si es otro que $OWNER_NAME, o --same-user si es $OWNER_NAME. $why, y en app/cache solo escribe $OWNER_NAME: si corre con otro, no puede dejarla."
    fi
    fail "$why, y sin ella no se sabe con qué usuario corre. Abra el sitio en el navegador y vuelva a lanzarlo, o dígalo: --same-user si es $OWNER_NAME, o --web-group=<grupo> si es otro."
}

find_environment() {
    local origin="" name
    if [ "$SAME_USER" = 0 ] && [ -z "$WEB_GROUP" ]; then
        if [ -z "$MARK_UID" ]; then no_mark; fi
        if [ "$MARK_UID" = 0 ] || [ "$MARK_GID" = 0 ]; then fail "según su marca, la web corre como root: corríjalo en el servidor antes de seguir."; fi
        name=$(group_name "$MARK_GID")
        if [ -z "$(account "$MARK_UID" 1)" ] || [ -z "$name" ]; then fail "la marca de la web nombra un usuario o un grupo que no existe en este equipo: abra el sitio y vuelva a lanzarlo."; fi
        origin=", según su marca del $(date -d "@$MARK_TIME" '+%d-%m-%Y %H:%M')"
        if [ "$MARK_UID" = "$OWNER" ]; then
            SAME_USER=1
        elif member_of "$MARK_GID"; then
            WEB_GROUP="$name"
        else
            #La marca la escribe el sitio: con ella sola no se le da a nadie un grupo que no tiene.
            fail "según su marca, la web corre con el grupo $name, y $OWNER_NAME no está en él. Compruebe que es el del servidor web y dígalo: --web-group=$name."
        fi
    fi
    if [ "$SAME_USER" = 1 ]; then
        FOLDER_GID=$(getent group "$FOLDER_GROUP" | cut -d: -f3)
        WEB_LINE="la web corre con el mismo usuario que el dueño$origin"
        if [ -n "$MARK_UID" ] && [ "$MARK_UID" != "$OWNER" ]; then WEB_LINE="$WEB_LINE. AVISO: su marca dice que corre con otro (n.º $MARK_UID)"; fi
        return
    fi
    ENVIRONMENT=other
    GROUP=$(getent group "$WEB_GROUP" | cut -d: -f3)
    if [ -z "$GROUP" ]; then fail "no existe el grupo $WEB_GROUP."; fi
    if [ "$GROUP" = 0 ]; then fail "el grupo de la web no puede ser el de root."; fi
    WEB_GROUP=$(group_name "$GROUP")
    FOLDER_GID="$GROUP"
    WEB_UIDS=$(getent passwd | awk -F: -v gid="$GROUP" '$4 == gid && $3 != 0 { printf "%s ", $3 }')
    if [ -n "$MARK_UID" ] && [ "$MARK_UID" != 0 ] && [ "$MARK_GID" = "$GROUP" ]; then WEB_UIDS="$WEB_UIDS$MARK_UID"; fi
    WEB_LINE="la web corre con otro usuario, del grupo $WEB_GROUP$origin"
    if [ "$MARK_UID" = "$OWNER" ]; then WEB_LINE="$WEB_LINE. AVISO: su marca dice que corre con $OWNER_NAME"; fi
}

#Una orden para root sobre algo que está en $1, una carpeta por encima de la cual puede mandar el sitio: primero entra, comprueba
#que está donde se dijo y usa solo el último nombre. chown -h no sigue ese, pero sí los de en medio.
order_in() {
    printf '(cd -P -- %q && [ "$PWD" = %q ] && %s)' "$1" "$1" "$2"
}

find_keys() {
    local parent="${APP%/*}" uid
    KEYS="$KEYS_FOUND"
    if [ "$KEYS" = new ]; then
        KEYS=none
        #En un servidor, fuera de private/ open_basedir no deja verla.
        if [ "$ENVIRONMENT" = same ]; then
            if [ "$PRIVATE_OK" = 1 ]; then KEYS=private; fi
        elif [ "$ROOT_OK" = 1 ]; then
            KEYS=root
        elif [ "$PRIVATE_OK" = 1 ]; then
            KEYS=private
        fi
        #En lo montado no se crea nada.
        if [ "$KEYS" = private ] && is_inside ../private "${MOUNTS[@]}"; then KEYS=none; fi
        if [ "$KEYS" != none ]; then KEYS_NEW=1; fi
    fi
    KEYS_PATH="$parent/secure-keys"
    if [ "$KEYS" = private ] || { [ "$KEYS" = none ] && [ "$ENVIRONMENT" = same ]; }; then KEYS_PATH="$parent/private/secure-keys"; fi
    if [ "$PRIVATE_LINK" = 1 ] && [ "$KEYS" = none ] && [ "$ENVIRONMENT" = same ]; then
        fail "$parent/private $PRIVATE_LINK_TEXT"
    fi
    if [ "$KEYS" = none ] || [ "$KEYS_NEW" = 1 ]; then return; fi
    #Otra cosa no es del sitio, y no se toca.
    uid=$(stat -c %u -- "$KEYS_PATH" 2>/dev/null)
    case " $OWNER $WEB_UIDS " in
        *" ${uid:--} "*) ;;
        *) fail "la carpeta de claves, $KEYS_PATH, no es ni del dueño del sitio ni de la web, sino de $(account "${uid:--}" 1 | grep . || echo "alguien que no se puede saber"). Mire qué hay dentro y, si es la del sitio, désela con esta orden, como root:"$'\n'"  $(order_in "${KEYS_PATH%/*}" "chown -h -- $OWNER_NAME: ${KEYS_PATH##*/}")"$'\n' ;;
    esac
}

#Qué falta para que haya carpeta de claves cuando el sitio no la puede crear. mkdir falla si ya hay un enlace; el dueño, solo
#de lo que se acaba de crear, nunca de algo que ya estaba; y el modo lo cambia la cuenta del sitio.
missing_keys() {
    local folder="$KEYS_PATH" mode=700 then="vuelva a lanzar el guion" owner uid create
    owner="$OWNER_NAME:$(group_name "$OWNER_GID")"
    if [ "${folder%/private/secure-keys}" != "$folder" ]; then
        if is_inside ../private "${MOUNTS[@]}"; then
            printf 'No hay carpeta de claves, y %q está montada, o en otro volumen: ahí el guion no crea nada. Lance esto como root y %s:\n  ' "${folder%/*}" "$then"
            order_in "${folder%/*}" "mkdir -m 700 -- secure-keys && chown -h -- $owner secure-keys"
            return
        fi
        folder="${folder%/*}" mode=751 then="$then, que crea dentro la de claves"
    fi
    create="mkdir -m $mode -- ${folder##*/} && chown -h -- $owner ${folder##*/}"
    uid=$(stat -c %u -- "$folder" 2>/dev/null)
    if [ -z "$uid" ]; then
        printf 'No hay carpeta de claves, y %s no la puede crear. Lance esto como root y %s:\n  ' "$OWNER_NAME" "$then"
        order_in "${folder%/*}" "$create"
    elif [ "$uid" = "$OWNER" ]; then
        printf 'No hay carpeta de claves, y los permisos de %q no dejan que %s la cree. Lance esto y %s:\n  %schmod %s -- %q%s' "$folder" "$OWNER_NAME" "$then" "$AS_SITE" "$mode" "$folder" "$AS_SITE_END"
    else
        printf 'No hay carpeta de claves, y %q no es de %s, sino de %s. Mire qué es. Si está vacía y es la del sitio, lance esto como root y %s:\n  ' "$folder" "$OWNER_NAME" "$(account "$uid" 1 | grep . || echo "el usuario n.º $uid")" "$then"
        order_in "${folder%/*}" "rmdir -- ${folder##*/} && $create"
    fi
}

show_intent() {
    echo "Sitio:   $APP"
    echo "Dueño:   $OWNER_NAME"
    echo "Entorno: $WEB_LINE."
    if [ "$ENVIRONMENT" = same ]; then
        echo "Permisos: $OWNER_NAME:$(group_name "$GROUP"), carpetas en 755 y archivos en 644; lo privado, en 700 y 600."
        if [ -n "$FOLDER_GID" ]; then
            echo "         La carpeta del sitio, $OWNER_NAME:$FOLDER_GROUP; de sus permisos solo se quita la escritura de grupo y de otros."
        else
            echo "         No existe el grupo $FOLDER_GROUP: la carpeta del sitio se queda con el grupo que tiene."
        fi
    else
        echo "Permisos: $OWNER_NAME:$WEB_GROUP, carpetas en 755 y archivos en 644; donde escribe la web, 2775 y 664; lo privado, en 2770 y 660."
    fi
    if [ "$KEYS" = none ]; then
        echo "Claves:  no hay carpeta de claves, y $OWNER_NAME no la puede crear."
    elif [ "$KEYS_NEW" = 1 ]; then
        echo "Claves:  $KEYS_PATH, que se va a crear."
    else
        echo "Claves:  $KEYS_PATH."
        if [ "$ENVIRONMENT" = same ] && [ "$KEYS" = root ] && [ "${APP##*/}" != src ]; then
            echo "         AVISO: si el servidor limita a PHP con open_basedir, como HestiaCP, la aplicación no la ve. La suya es ${APP%/*}/private/secure-keys."
        fi
    fi
    if [ "$USE_GIT" = 0 ] && { [ -e .git ] || [ -e ../.git ]; }; then echo "Git:     como root no se consulta; los ejecutables que versione pasan a 644."; fi
}

confirm() {
    local answer
    if [ "$ENVIRONMENT" = other ]; then echo "Detenga antes el servidor web: mientras se ajusta, no puede escribir en sus carpetas."; fi
    printf '¿Aplicar estos cambios? [s/N] '
    read -r answer || answer=""
    case "$answer" in
        s | S | si | Si | SI | sí | Sí | SÍ | y | Y | yes) ;;
        *) echo; echo "Sin confirmar: no se ha cambiado nada."; exit 1 ;;
    esac
}

#Dueños, cerrar, grupos, ajustar y comprobar; se repite por lo que haya nacido mientras tanto.
apply_changes() {
    local round uid
    TOUCHED=1
    trap 'echo; echo "Interrumpido: NO se ha terminado. Vuelva a lanzarlo." >&2; exit 130' INT TERM HUP
    for round in 1 2 3; do
        uid=$(stat -c %u .)
        if [ "$uid" != "$FOLDER_UID" ] && [ "$uid" != "$OWNER" ]; then fail "la carpeta del sitio ha cambiado de dueño mientras tanto."; fi
        #Sin elevar no hay nada de otro usuario, y una carpeta en la que el dueño no entra la arregla el cierre.
        if [ "$ELEVATED" = 1 ]; then change_owners user || fail "no se pudieron cambiar los dueños."; fi
        site_shown close 5
        RESULT=$?
        if [ "$RESULT" = 4 ]; then continue; fi
        if [ "$RESULT" != 0 ]; then fail "no se pudo cerrar el sitio."; fi
        #Root, solo con la vista. Sin ella no había nada que cambiar: se comprobó antes de empezar.
        if [ "$OPERATOR" != 0 ] || [ "$ELEVATED" = 1 ]; then change_owners group || fail "no se pudieron cambiar los dueños."; fi
        site_shown apply 5
        RESULT=$?
        if [ "$RESULT" = 4 ]; then continue; fi
        if [ "$RESULT" != 0 ]; then fail "no se pudieron ajustar los permisos."; fi
        site_shown review 0
        RESULT=$?
        [ "$RESULT" = 3 ] || break
    done
    if [ "$RESULT" = 4 ]; then fail "no se pudo cerrar todo, o algo siguió creando archivos mientras tanto: detenga el servidor web, o el PHP del sitio."; fi
}

main() {
    local status
    TOUCHED=0
    OPERATOR=$(id -u)
    USE_GIT=1
    if [ "$OPERATOR" = 0 ]; then
        USE_GIT=0
        PATH="$SAFE_PATH"
        export PATH
    fi
    umask 022
    read_arguments "$@"
    check_tools
    enter_site
    find_owner
    ask_site
    find_environment
    find_keys

    show_intent
    echo
    echo "Por cambiar:"
    site_shown review 5
    status=$?
    case "$status" in 0 | 3 | 5) ;; *) fail "no se pudo revisar el sitio." ;; esac
    if [ "$KEYS" = none ]; then
        echo "- $(missing_keys)" | clean
    elif [ "$status" = 0 ] || { [ "$status" = 5 ] && [ "$CHECK" = 1 ]; }; then
        echo "  Nada que cambiar: todo está como debe."
        exit 0
    fi
    echo
    if [ "$CHECK" = 1 ]; then
        ELEVATE=(env PATH="$SAFE_PATH" LC_ALL=C)
        if [ "$OPERATOR" = 0 ] && wrong_owners any && ! can_view; then echo "AVISO: aquí no se podrían cambiar los dueños, y el guion se pararía: $NO_VIEW"; fi
        echo "Solo se ha mirado: no se ha cambiado nada."
        exit 3
    fi

    #Si se va a poder, antes de empezar.
    ELEVATE=(env PATH="$SAFE_PATH" LC_ALL=C)
    ELEVATED=0
    if [ "$OPERATOR" = 0 ]; then ELEVATED=1; fi
    if [ "$OPERATOR" != 0 ] && [ "$ENVIRONMENT" = other ] && ! member_of "$GROUP"; then
        fail "$OWNER_NAME no está en el grupo $WEB_GROUP, y sin él las carpetas nuevas no heredarían el grupo. Añádalo (sudo usermod -aG $WEB_GROUP $OWNER_NAME), vuelva a entrar en la sesión y láncelo otra vez."
    fi
    if [ "$OPERATOR" != 0 ] && wrong_owners elevated; then
        ELEVATE=(sudo env PATH="$SAFE_PATH" LC_ALL=C)
        ELEVATED=1
        echo "Hay cosas de otro usuario o de un grupo que $OWNER_NAME no puede poner: hace falta sudo."
    fi
    if [ "$YES" = 0 ]; then confirm; fi
    if [ "${ELEVATE[0]}" = sudo ] && ! { command -v sudo >/dev/null && sudo -v; }; then
        echo "Error: no se puede usar sudo con esta cuenta. No se ha cambiado nada." >&2
        root_order "$APP"
        exit 1
    fi
    if [ "$ELEVATED" = 1 ] && ! can_view; then
        if wrong_owners any; then
            printf '%s\n' "$VIEW_ERROR" | clean >&2
            fail "hay dueños o grupos que cambiar, y $NO_VIEW"
        fi
        ELEVATE=(env PATH="$SAFE_PATH" LC_ALL=C)
        ELEVATED=0
    fi

    apply_changes
    if [ "$RESULT" = 3 ] || [ "$KEYS" = none ]; then
        echo "No quedó como debe:" >&2
        site_shown review 50 >&2
        if [ "$KEYS" = none ]; then echo "- $(missing_keys)" | clean >&2; fi
        fail "lo de arriba está sin ajustar."
    fi
    if [ "$RESULT" != 0 ] && [ "$RESULT" != 5 ]; then fail "no se pudo comprobar el resultado."; fi
    echo "Terminado: se ha comprobado todo y está como debe."
    if [ "$OPERATOR" = 0 ]; then
        echo "El servidor de los estáticos (nginx) puede seguir entregando hasta un minuto lo que acaba de cerrarse, por su caché: recargarlo lo corta ya."
    fi
    exit 0
}

#En una sola línea y al final: nada corre hasta haber leído el guion entero.
if [ "${1:-}" = --site-process ]; then shift; site_main "$@"; exit $?; else main "$@"; exit $?; fi
