<?php

//El valor de una búsqueda viaja como DATO, no como SQL. Ver T150 y la LEY 24.
//@areas src/app/classes/Directory/
//@areas src/app/classes/Documents/
//@areas src/app/classes/Forms/
//@areas src/app/classes/News/
//@areas src/app/classes/Organizations/
//@areas src/app/classes/PiecesPHP/BuiltIn/
//@areas src/app/classes/Publications/
//@areas src/app/classes/SystemApprovals/
//@lane base lee tablas enteras, que las de la base cambian

use PiecesPHP\Core\Database\ORM\Statements\Critery\HavingItem;
use PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItem;
use PiecesPHP\Core\Database\ORM\Statements\HavingSegment;
use PiecesPHP\Core\Database\ORM\Statements\WhereSegment;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Utilities\Helpers\DataTablesHelper;
use PiecesPHP\Terminal\CliActions;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Factory\UriFactory;
use Slim\Psr7\Headers;

$cliTaskName = 'unit-tests';
$cliTaskFlag = 'core/sql-placeholders';
$cliTaskDescription = 'La búsqueda de países manda el valor por marcador, no concatenado';

CliActions::make("{$cliTaskName}:{$cliTaskFlag}", function ($args) {

    echoTerminal('[TEST:SqlPlaceholders] Iniciando suite...', true, "\r\n", '33');
    echoTerminal('');

    $passed = 0;
    $failed = 0;

    $check = function (bool $condition, string $name, ?string $detail = null) use (&$passed, &$failed) {
        if ($condition) {
            $passed++;
            echoTerminal("   \e[32m[PASÓ]\e[39m {$name}");
        } else {
            $failed++;
            echoTerminal("   \e[31m[FALLÓ]\e[39m {$name}");
        }
        if ($detail !== null) {
            echoTerminal("      - {$detail}");
        }
        return $condition;
    };

    //Se omite el caso, no la suite: el criterio de apagado es el de GatesTask::moduleStates().
    $omitir = function (string $caso, string ...$clases): bool {
        $apagados = array_values(array_filter($clases, fn (string $clase): bool => constant("{$clase}::ENABLE") === false));
        if ($apagados === []) {
            return false;
        }
        $nombres = array_map(fn (string $clase): string => mb_substr($clase, (int) strrpos($clase, '\\') + 1, -6), $apagados);
        echoTerminal("   [OMITIDO] {$caso}: " . implode(' y ', $nombres) . (count($nombres) > 1 ? ' apagados' : ' apagado'));
        return true;
    };
    $mDirectory = \Directory\DirectoryRoutes::class;
    $mDocuments = \Documents\DocumentsRoutes::class;
    $mCategories = \Forms\Categories\CategoriesRoutes::class;
    $mDocumentTypes = \Forms\DocumentTypes\DocumentTypesRoutes::class;
    $mNews = \News\NewsRoutes::class;
    $mOrganizations = \Organizations\OrganizationsRoutes::class;
    $mBanner = \PiecesPHP\BuiltIn\Banner\BuiltInBannerRoutes::class;
    $mGeo = \PiecesPHP\Geo\GeoRoutes::class;
    $mApprovals = \SystemApprovals\SystemApprovalsRoutes::class;

    //Una comilla simple es el carácter que decide: o va como dato, o cierra la cadena del SQL.
    $conComilla = "O'Brien";
    $tabla = 'countries';

    //──── 1. La vía parametrizada ───────────────────────────────────────────────────────
    echoTerminal('[1/20]WhereSegment deja la comilla FUERA del SQL');

    $segmento = new WhereSegment([
        WhereItem::like(
            "UPPER({$tabla}.name)",
            $conComilla . '%',
            '',
            'UPPER(' . WhereItem::REPLACEMENT_VALUE_ON_RIGHT_WRAP_FUNCTION . ')'
        ),
    ]);

    $sql = $segmento->toString();
    $valores = $segmento->getReplacementValues();

    $check(mb_strpos($sql, "'") === false, 'el SQL generado NO contiene ninguna comilla simple', $sql);
    $check(mb_strpos($sql, $conComilla) === false, 'el SQL generado NO contiene el valor buscado');
    $check(mb_strpos($sql, ':') !== false, 'el SQL generado lleva un MARCADOR con dos puntos');
    $check(
        in_array($conComilla . '%', array_values($valores), true),
        'y el valor, con su comilla intacta, viaja en los valores de reemplazo',
        (string) json_encode($valores, JSON_UNESCAPED_UNICODE)
    );
    echoTerminal(' ');

    //──── 2. La discriminante ───────────────────────────────────────────────────────────
    echoTerminal('[2/20]DISCRIMINANTE: la vía de cadena mete la comilla en el SQL');

    //Esto es lo que hacía `Country::search()`. Solo se compone: no se ejecuta contra nada.
    $comoAntes = "UPPER({$tabla}.name) LIKE UPPER('{$conComilla}%')";
    $check(
        mb_strpos($comoAntes, "'{$conComilla}") !== false,
        'la interpolación deja la comilla DENTRO de la sentencia',
        'Sin esto, «no hay comillas en el SQL» pasaría también con una cadena vacía.'
    );
    echoTerminal(' ');

    //──── 3. `having()` concatena igual, y su segmento también prepara ──────────────────
    echoTerminal('[3/20]HavingSegment deja la comilla FUERA del HAVING');

    //`City::search()` usa `having` y no `where` porque filtra por `countryID`, un alias del
    //SELECT. `having(string)` concatena igual: `"HAVING ({$having})"`.
    $criteria = [
        new HavingItem(
            "UPPER({$tabla}.name)",
            HavingItem::LIKE_OPERATOR,
            $conComilla . '%',
            '',
            'UPPER(' . HavingItem::REPLACEMENT_VALUE_ON_RIGHT_WRAP_FUNCTION . ')'
        ),
        new HavingItem('countryID', HavingItem::EQUAL_OPERATOR, 5),
    ];
    $criteria[0]->setAfterOperator(HavingItem::AND_OPERATOR);
    $having = new HavingSegment($criteria);

    $sqlHaving = $having->toString();
    $valoresHaving = $having->getReplacementValues();

    $check(mb_strpos($sqlHaving, "'") === false, 'el HAVING generado NO contiene ninguna comilla simple', $sqlHaving);
    $check(
        in_array($conComilla . '%', array_values($valoresHaving), true),
        'y el valor, con su comilla intacta, viaja en los valores de reemplazo'
    );
    $check(
        mb_substr_count($sqlHaving, ':') === 2,
        'los DOS criterios llevan marcador, no solo el del LIKE',
        (string) json_encode($valoresHaving, JSON_UNESCAPED_UNICODE)
    );
    echoTerminal(' ');

    //──── 4. Que los arreglos sigan puestos ─────────────────────────────────────────────
    echoTerminal('[4/20]Las búsquedas arregladas siguen por la vía parametrizada');

    //Se pregunta al censo, que tokeniza. Si vuelve la interpolación, `Country.php` reaparece
    //en la lista CONFIRMADO y esta comprobación se pone roja.
    $raiz = dirname(basepath(''));
    $censo = $raiz . '/bin/censo-sql-concatenado';

    if (!is_file($censo)) {
        $check(false, 'existe bin/censo-sql-concatenado', 'sin el instrumento no se comprueba nada');
    } else {
        $salida = [];
        $estado = 0;
        //RETORNO-IGNORADO: `exec()` devuelve la última línea; aquí se lee $salida entera.
        exec('cd ' . escapeshellarg($raiz) . ' && ' . escapeshellarg($censo) . ' 2>&1', $salida, $estado);

        $arregladas = ['Country.php', 'Point.php', 'State.php', 'City.php'];
        $seccion = '';
        $reaparecidas = [];
        foreach ($salida as $linea) {
            if (mb_strpos($linea, '── CONFIRMADO') === 0) {
                $seccion = 'CONFIRMADO';
                continue;
            }
            if (mb_strpos($linea, '── REVISAR') === 0) {
                $seccion = 'REVISAR';
                continue;
            }
            if ($seccion !== 'CONFIRMADO' || mb_strpos($linea, 'search()') === false) {
                continue;
            }
            foreach ($arregladas as $archivo) {
                if (mb_strpos($linea, 'Locations/Controllers/' . $archivo) !== false) {
                    $reaparecidas[] = mb_substr($archivo, 0, -4);
                }
            }
        }

        //`DocumentsController::searchDropdown` usa `having` y se arregló en AL.
        $seccion = '';
        foreach ($salida as $linea) {
            if (mb_strpos($linea, '── CONFIRMADO') === 0) {
                $seccion = 'CONFIRMADO';
                continue;
            }
            if (mb_strpos($linea, '── ') === 0) {
                $seccion = '';
                continue;
            }
            //POR MÉTODO, NO POR ARCHIVO: `dataTablesExplorer` es otro sujeto y ponía roja la
            //puerta sin que nadie hubiera roto `searchDropdown`. Ver T154.
            if ($seccion === 'CONFIRMADO' && mb_strpos($linea, 'DocumentsController.php') !== false
                && mb_strpos($linea, 'searchDropdown()') !== false) {
                $reaparecidas[] = 'DocumentsController::searchDropdown';
            }
        }

        $check($estado === 0, 'el censo corrió y su canario no cayó');
        $check(
            count($reaparecidas) === 0,
            'ninguna de las CUATRO búsquedas de Locations figura entre los CONFIRMADO',
            count($reaparecidas) > 0
                ? 'VOLVIÓ LA CONCATENACIÓN en: ' . implode(', ', $reaparecidas)
                : 'Country, Point, State y City van por segmento preparado.'
        );
    }
    echoTerminal(' ');

    //──── 5. Las listas `IN (...)`, que no se pueden parametrizar, validan el dominio ───
    echoTerminal('[5/20]Las cuatro listas `IN (...)` siguen validando el dominio');

    //`IN` no lleva marcador: lo que cierra el agujero es la VALIDACIÓN, y quitarla NO mueve el
    //censo. Por eso esto mira la FUENTE. Ver T152.
    $raizSrc = rtrim(str_replace('\\', '/', basepath('')), '/');
    $validaciones = [
        'PiecesPHP/App/Locations/Controllers/City.php' => ["array_map('intval', \$ids)"],
        'PiecesPHP/App/Locations/Controllers/State.php' => ["array_map('intval', \$ids)"],
        'PiecesPHP/App/Locations/Controllers/Country.php' => ["array_map('intval', \$ids)", 'p{L}\\p{N} \\-]{1,60}'],
    ];

    foreach ($validaciones as $relativo => $marcas) {
        $codigo = (string) @file_get_contents($raizSrc . '/app/classes/' . $relativo);
        foreach ($marcas as $marca) {
            $check(
                $codigo !== '' && mb_strpos($codigo, $marca) !== false,
                basename($relativo) . ' conserva la validación «' . mb_substr($marca, 0, 34) . '»',
                $codigo === '' ? 'no se pudo leer el archivo' : null
            );
        }
    }
    echoTerminal(' ');

    //──── 6. `UsersController::searchDropdown` ──────────────────────────────────────────
    echoTerminal('[6/20]El desplegable de usuarios: `having` preparado y `NOT IN` validado');

    //El `having` se arregló de verdad y el `NOT IN` NO puede arreglarse: solo se valida. Quitar
    //la validación NO mueve el censo, así que esto mira la FUENTE. Ver T153.
    $usersController = (string) @file_get_contents($raizSrc . '/app/classes/PiecesPHP/UserSystem/Controllers/UsersController.php');

    $marcasUsers = [
        "array_filter(\$ignoreTypes, 'is_numeric')" => '`is_numeric` filtra ANTES de `intval`',
        'array_keys(UserTypes::priorities())' => 'la lista blanca son los SIETE tipos declarados',
        'HavingSegment($criteriosHaving)' => 'la búsqueda va por HavingSegment',
    ];
    foreach ($marcasUsers as $marca => $porQue) {
        $check(
            $usersController !== '' && mb_strpos($usersController, $marca) !== false,
            'searchDropdown: ' . $porQue,
            $usersController === '' ? 'no se pudo leer UsersController.php' : null
        );
    }

    //`ActiveRecord::having()` SUSTITUYE, no acumula: con el criterio de `status` en un `having`
    //propio, el de la búsqueda lo borraba y reaparecían los usuarios eliminados.
    $check(
        $usersController !== '' && mb_strpos($usersController, 'having("status !=') === false,
        'searchDropdown: el criterio de `status` YA NO va en un `having` aparte',
        'Si vuelve, el `having` de la búsqueda lo pisa y los eliminados reaparecen al escribir.'
    );

    //JSY: la consulta vive en `dropdownRows` y los tipos y estados excluidos van con «!=» por marcador: no queda NINGÚN
    //sitio de UsersController en el censo; si vuelve uno (CONFIRMADO, DECLARADO o REVISAR), alguien volvió a concatenar.
    if (isset($salida) && is_array($salida)) {
        $seccion = '';
        $donde = '';
        foreach ($salida as $linea) {
            if (mb_strpos($linea, '── ') === 0) {
                $seccion = mb_strpos($linea, '── CONFIRMADO') === 0 ? 'CONFIRMADO'
                    : (mb_strpos($linea, '── DECLARADO') === 0 ? 'DECLARADO' : (mb_strpos($linea, '── REVISAR') === 0 ? 'REVISAR' : ''));
                continue;
            }
            if ($seccion !== '' && mb_strpos($linea, 'UsersController.php') !== false && mb_strpos($linea, 'dropdownRows()') !== false) {
                $donde = $seccion;
            }
        }
        $check(
            $donde === '',
            'dropdownRows (el selector de usuarios) no concatena: UsersController no figura en el censo',
            "el censo lo pone en {$donde}."
        );
    }
    echoTerminal(' ');

    //──── 7. Los fragmentos de DataTables, que no admiten marcador ──────────────────────
    echoTerminal('[7/20]Los fragmentos `where_string`/`having_string` validan su dominio');

    //No hay vía preparada para un fragmento de SQL, así que lo que cierra el agujero es la
    //VALIDACIÓN — y quitarla NO mueve el censo. Por eso esto mira la FUENTE. Ver T155.
    $fragmentos = [
        'classes/PiecesPHP/App/Locations/Controllers/Country.php' => [
            "'where_segment' => \$regionSegment" => 'countriesDataTables ya va POR MARCADOR',
            'self::regionNameOrNull($nombre)' => 'countries(), que sigue en `IN (...)`, conserva el patrón',
        ],
        'classes/SystemApprovals/Controllers/SystemApprovalsController.php' => [
            'Validator::isInteger($elapsedDaysFilter)' => 'elapsedDays es entero, no cadena',
        ],
        'classes/Publications/Controllers/PublicationsController.php' => [
            'PublicationMapper::VISIBILITIES)' => 'visibility va contra la lista blanca declarada',
        ],
    ];

    //LAS MIGRADAS: si alguna volviera a `where_string`, su valor volvería a concatenarse y el
    //censo NO lo diría solo, porque su entrada declarada ya no existe.
    $migradas = [
        'classes/PiecesPHP/App/Locations/Controllers/Country.php' => 'countriesDataTables',
        'classes/PiecesPHP/App/Locations/Controllers/State.php' => 'statesDataTables',
        'classes/Documents/Controllers/DocumentsController.php' => 'dataTablesExplorer',
        'classes/PiecesPHP/UserSystem/Controllers/UsersController.php' => 'dataTablesRequestUsers',
    ];
    foreach ($migradas as $relativo => $metodo) {
        $codigo = (string) @file_get_contents($raizSrc . '/app/' . $relativo);
        $check(
            $codigo !== '' && mb_strpos($codigo, "'where_segment' =>") !== false,
            basename($relativo) . "::{$metodo} sigue en `where_segment`",
            $codigo === '' ? 'no se pudo leer el archivo' : null
        );
    }

    foreach ($fragmentos as $relativo => $marcas) {
        $codigo = (string) @file_get_contents($raizSrc . '/app/' . $relativo);
        foreach ($marcas as $marca => $porQue) {
            $check(
                $codigo !== '' && mb_strpos($codigo, $marca) !== false,
                basename($relativo) . ': ' . $porQue,
                $codigo === '' ? 'no se pudo leer el archivo' : null
            );
        }
    }

    //UNA SOLA COPIA DEL PATRÓN. Si reaparece una segunda, la factorización se deshizo y las
    //dos comparaciones por nombre vuelven a poder divergir.
    $country = (string) @file_get_contents($raizSrc . '/app/classes/PiecesPHP/App/Locations/Controllers/Country.php');
    $copiasPatron = mb_substr_count($country, 'p{L}');
    $check(
        $copiasPatron === 1,
        'el patrón de región existe UNA sola vez en Country.php',
        "copias encontradas: {$copiasPatron}"
    );

    //Desde #049 exige que NO esté: el HAVING va por segmento y ya no concatena. En AO exigía lo contrario (T162).
    $declaradas = (string) @file_get_contents($raizSrc . '/../files/dev/sql-concat-declared.json');
    $aprobaciones = (string) @file_get_contents($raizSrc . '/app/classes/SystemApprovals/Controllers/SystemApprovalsController.php');
    $check(
        $declaradas !== '' && mb_strpos($declaradas, 'SystemApprovalsController.php::dataTables') === false,
        'SystemApprovalsController::dataTables ya NO está declarado: su HAVING va por segmento desde #049'
    );
    $check(
        $aprobaciones !== '' && mb_strpos($aprobaciones, "'where_segment' => \$whereSegment") !== false,
        'y su `referenceAlias` va POR MARCADOR, no en el fragmento de cadena'
    );
    echoTerminal(' ');

    //──── 8. Las claves de segmento de DataTablesHelper ─────────────────────────────────
    echoTerminal('[8/20]`where_segment` prepara, y sin él la vía de cadena sigue intacta');

    //La forma EXACTA que usa `Country::countriesDataTables` tras migrar. Si el valor dejara de
    //viajar por reemplazo, la comilla volvería a la sentencia. Ver T156.
    $segmentoRegion = new WhereSegment([
        new WhereItem(
            'UPPER(region)',
            WhereItem::EQUAL_OPERATOR,
            $conComilla,
            '',
            'UPPER(' . WhereItem::REPLACEMENT_VALUE_ON_RIGHT_WRAP_FUNCTION . ')'
        ),
    ]);
    $sqlRegion = $segmentoRegion->toString();
    $valoresRegion = $segmentoRegion->getReplacementValues();

    $check(mb_strpos($sqlRegion, "'") === false, 'el WHERE de región NO lleva ninguna comilla', $sqlRegion);
    $check(mb_strpos($sqlRegion, $conComilla) === false, 'el valor con comilla NO está en la sentencia');
    $check(in_array($conComilla, array_values($valoresRegion), true), 'el valor viaja ENTERO en los reemplazos');
    $check(mb_strpos($sqlRegion, 'UPPER(:') !== false, 'el marcador va envuelto en UPPER(), como la cadena de antes');

    //COLUMNA REPETIDA, ALIAS DISTINTO. `dataTablesRequestUsers` compara `status` y `type` dos
    //veces cada una; si dos alias colisionaran, se perdería un valor SIN ruido.
    $itemsRepetidos = [];
    foreach ([['id', 9], ['status', 6], ['type', 0], ['type', 1], ['status', 2]] as $par) {
        $itemsRepetidos[] = new WhereItem($par[0], WhereItem::NOT_EQUAL_OPERATOR, $par[1], WhereItem::AND_OPERATOR);
    }
    $segmentoRepetidos = new WhereSegment($itemsRepetidos);
    $check(
        count($segmentoRepetidos->getReplacementValues()) === $segmentoRepetidos->countCriteria(),
        'cinco criterios con columnas repetidas dan CINCO alias distintos',
        'criterios: ' . $segmentoRepetidos->countCriteria() . ', alias: ' . count($segmentoRepetidos->getReplacementValues())
    );

    //LO QUE PROTEGE A LAS QUE NO HAN MIGRADO: sin las claves nuevas, la vía de cadena tiene
    //que seguir ahí, en los DOS modelos y para las DOS cláusulas; el WHERE, también en el total (P38).
    $helper = (string) @file_get_contents($raizSrc . '/app/core/psr4/PiecesPHP/Core/Utilities/Helpers/DataTablesHelper.php');
    $ramas = [
        '} elseif (mb_strlen($where) > 0) {' => 3,
        '} elseif (mb_strlen($having) > 0) {' => 2,
    ];
    foreach ($ramas as $rama => $esperadas) {
        $vistas = mb_substr_count($helper, $rama);
        $check(
            $vistas === $esperadas,
            'la vía de cadena sigue en pie: ' . $esperadas . ' rama(s) de «' . mb_substr($rama, 9, 22) . '»',
            "encontradas: {$vistas}"
        );
    }

    //LAS DOS GUARDAS DE EXCLUSIÓN MUTUA. La tercera de AP se retiró en AX y su sitio lo ocupa
    //la sección 11, que EJECUTA: una guarda no se borra, se sustituye. Ver T163.
    $guardas = [
        '`where_string` y `where_segment` son excluyentes',
        '`having_string` y `having_segment` son excluyentes',
    ];
    foreach ($guardas as $guarda) {
        $check(
            mb_strpos($helper, $guarda) !== false,
            'process() se niega a: ' . mb_substr($guarda, 0, 46)
        );
    }
    echoTerminal(' ');

    //──── 9. LA QUE EJECUTA (LEY 29) ────────────────────────────────────────────────────
    echoTerminal('[9/20]El SQL de `process()` con segmento se EJECUTA de verdad');

    //LEY 29: las ocho secciones de arriba comparan CADENAS, y ninguna vio la 665. Ver T160.
    $modelo = \PiecesPHP\App\Locations\Mappers\CountryMapper::model();
    $segmentoEjecutable = new WhereSegment([
        new WhereItem('UPPER(region)', WhereItem::EQUAL_OPERATOR, 'NONE', '',
            'UPPER(' . WhereItem::REPLACEMENT_VALUE_ON_RIGHT_WRAP_FUNCTION . ')'),
    ]);
    $modelo->select(['id'])->where($segmentoEjecutable);

    //LA MISMA ENVOLTURA QUE ARMA `process()` para su conteo filtrado.
    $sqlDerivado = 'SELECT COUNT(*) AS total FROM (' . $modelo->getCompiledSQL(true) . ') AS table_derivate';

    $ejecutado = false;
    $motivo = '';
    try {
        $sentencia = $modelo->prepare($sqlDerivado);
        $sentencia->execute();
        $sentencia->fetchAll();
        $sentencia->closeCursor();
        $ejecutado = true;
    } catch (\Throwable $errorEjecucion) {
        $motivo = $errorEjecucion->getMessage();
    }

    //SIN BASE NO HAY VEREDICTO, Y SE DICE. Un verde que no ejecutó es LEY 18.
    $check(
        $ejecutado,
        'el SQL de conteo filtrado con segmento SE EJECUTA contra la base',
        $ejecutado ? mb_substr($sqlDerivado, 0, 110) : "NO PUEDO EJECUTAR AQUÍ: {$motivo}"
    );

    //DISCRIMINANTE: sin esto, la comprobación de arriba no sabría qué está probando.
    $sqlDepuracion = $modelo->getCompiledSQL();
    $check(
        mb_strpos($sqlDepuracion, ':WH') === false && mb_strpos($sqlDepuracion, 'WH') !== false,
        'DISCRIMINANTE: `getCompiledSQL()` sin argumento deja el alias SIN los dos puntos',
        'Por eso `process()` tiene que llamarla SIEMPRE con `true`.'
    );
    echoTerminal(' ');

    //──── 10. EL FILTRO DE APROBACIONES, EJECUTADO EN DOS IDIOMAS ───────────────────────
    echoTerminal('[10/20]El desplegable de aprobaciones manda el CRUDO en cualquier idioma');

    //LEY 29: esto CONSULTA. Y la clave es `app_lang`, no `lang`. Ver T162.
    if (!$omitir('10 desplegable de aprobaciones', $mApprovals)) {
        $idiomaPrevio = get_config('app_lang');
        $clavesPorIdioma = [];
        $textosPorIdioma = [];
        foreach (['es', 'en'] as $idioma) {
            set_config('app_lang', $idioma);
            $opciones = \SystemApprovals\Mappers\SystemApprovalsMapper::getReferencesAliases();
            $clavesPorIdioma[$idioma] = array_keys($opciones);
            $textosPorIdioma[$idioma] = array_values($opciones);
        }
        set_config('app_lang', $idiomaPrevio);

        //DISCRIMINANTE: sin traducción efectiva, «claves iguales» pasaría siempre.
        $check(
            $textosPorIdioma['es'] !== $textosPorIdioma['en'],
            'DISCRIMINANTE: los TEXTOS sí cambian entre `es` y `en`',
            'en: ' . (string) json_encode($textosPorIdioma['en'], \JSON_UNESCAPED_UNICODE)
        );
        $check(
            $clavesPorIdioma['es'] === $clavesPorIdioma['en'],
            'las CLAVES del desplegable son las mismas en `es` y en `en`',
            'es: ' . json_encode($clavesPorIdioma['es'], \JSON_UNESCAPED_UNICODE)
                . ' | en: ' . json_encode($clavesPorIdioma['en'], \JSON_UNESCAPED_UNICODE)
        );

        //LA LISTA BLANCA SALE DEL CONTRATO, no de la base: cada handler declara sus textos.
        $tiposDeclarados = \SystemApprovals\Util\SystemApprovalManager::getInstance()->getContentTypes();
        $check(
            in_array('Usuario independiente', $tiposDeclarados, true),
            'la lista blanca incluye el segundo texto de UsersApprovalHandler',
            (string) json_encode($tiposDeclarados, \JSON_UNESCAPED_UNICODE)
        );
        $fueraDeLista = array_diff($clavesPorIdioma['es'], $tiposDeclarados);
        $check(
            count($fueraDeLista) === 0,
            'todo alias guardado en la base está DECLARADO por algún handler',
            count($fueraDeLista) > 0
                ? 'SIN DECLARAR: ' . json_encode(array_values($fueraDeLista), \JSON_UNESCAPED_UNICODE)
                : 'la lista blanca cubre lo que hay.'
        );
    }
    echoTerminal(' ');

    //──── 11. LO QUE SUSTITUYE A LA GUARDA DE AP (LEY 30) ───────────────────────────────
    echoTerminal('[11/20]El grupo de búsqueda se une con AND, no con OR');

    //AP prohibía `having_segment` con búsqueda activa porque `HavingSegment` no agrupaba. Con
    //v4.1.0 agrupa, y esto es lo que ocupa el sitio de aquella guarda. Ver T163.
    $criterioPrograma = new HavingItem('organizationID', HavingItem::EQUAL_OPERATOR, 12, HavingItem::AND_OPERATOR);
    $segmentoConGrupo = new HavingSegment([$criterioPrograma]);

    //Sin `setAccessible()`: desde 8.1 no hace nada y en 8.5 es deprecacion, que aqui es fatal.
    $reflexion = new \ReflectionMethod(\PiecesPHP\Core\Utilities\Helpers\DataTablesHelper::class, 'generateHavingGroup');
    $grupoBusqueda = $reflexion->invokeArgs(null, [
        ['title', 'autor'],
        [['searchable' => 'true'], ['searchable' => 'true']],
        ['value' => 'a'],
        'tabla',
        [],
    ]);
    $segmentoConGrupo->addGroup($grupoBusqueda);
    //EL GRUPO NO PUEDE IR EL ULTIMO, y ahi estaba mi error: `HavingSegment::toString()` suprime
    //el operador del ultimo, asi que en esa posicion el defecto no se ve. Se pone uno detras.
    $segmentoConGrupo->addCriteria([new HavingItem('status', HavingItem::EQUAL_OPERATOR, 1)]);
    $sqlGrupo = $segmentoConGrupo->toString();

    $check(mb_strpos($sqlGrupo, ') AND (') !== false, 'los dos grupos se unen con `) AND (`', $sqlGrupo);
    $check(mb_strpos($sqlGrupo, ') OR (') === false, 'y NO con `) OR (`, que anularía el criterio anterior');
    $check(
        mb_substr_count($sqlGrupo, ':WH') === $segmentoConGrupo->countCriteria()
            && count($segmentoConGrupo->getReplacementValues()) === $segmentoConGrupo->countCriteria(),
        'hay tantos marcadores y tantos valores como criterios',
        'criterios: ' . $segmentoConGrupo->countCriteria() . ' | marcadores: ' . mb_substr_count($sqlGrupo, ':WH')
    );
    $check(mb_strpos($sqlGrupo, '%A%') === false, 'el valor buscado NO aparece literal en el SQL');

    //Y SE EJECUTA CONTRA LA BASE, con un valor normal. LEY 29.
    $modeloGrupo = \PiecesPHP\App\Locations\Mappers\CountryMapper::model();
    $modeloGrupo->select(['id'])->having(new HavingSegment([
        new HavingItem('id', HavingItem::NOT_EQUAL_OPERATOR, -1, HavingItem::AND_OPERATOR),
    ]));
    $ejecutoGrupo = false;
    $motivoGrupo = '';
    try {
        $sentenciaGrupo = $modeloGrupo->prepare($modeloGrupo->getCompiledSQL(true));
        $sentenciaGrupo->execute();
        $sentenciaGrupo->fetchAll();
        $sentenciaGrupo->closeCursor();
        $ejecutoGrupo = true;
    } catch (\Throwable $errorGrupo) {
        $motivoGrupo = $errorGrupo->getMessage();
    }
    $check(
        $ejecutoGrupo,
        'un HAVING con grupo SE EJECUTA contra la base',
        $ejecutoGrupo ? null : "NO PUEDO EJECUTAR AQUÍ: {$motivoGrupo}"
    );
    echoTerminal(' ');

    //──── 12. El Directorio: precedencia, y la búsqueda de la tabla derivada ──────────────────
    echoTerminal('[12/20]`AllProfiles` parentiza, y `processFromQuery` va por marcador');

    //`A AND B OR C` se lee `(A AND B) OR C`: sin los paréntesis, los usuarios se listaban sin
    //comprobar su aprobación. Ver T166.
    $perfiles = (string) @file_get_contents($raizSrc . '/app/classes/Directory/Controllers/AllProfilesController.php');
    $check(
        $perfiles !== '' && mb_strpos($perfiles, 'AND (userType IS NULL OR userType IN') !== false,
        'AllProfiles: el criterio de tipo va PARENTIZADO',
        'Sin el paréntesis, `AND` liga más fuerte y la aprobación solo filtra organizaciones.'
    );

    //`processFromQuery` compone SQL crudo: su búsqueda es la última que concatenaba.
    $helperAz = (string) @file_get_contents($raizSrc . '/app/core/psr4/PiecesPHP/Core/Utilities/Helpers/DataTablesHelper.php');
    $check(
        $helperAz !== '' && mb_strpos($helperAz, '$havingGroup = self::generateHavingGroup(') !== false,
        'processFromQuery: la búsqueda usa `generateHavingGroup()`'
    );
    $check(
        $helperAz !== '' && mb_strpos($helperAz, '$limitPrepared->execute($havingValores)') !== false
            && mb_strpos($helperAz, '$totalCountPrepared->execute();') !== false,
        'y los valores se atan SOLO a las dos sentencias que llevan el HAVING',
        'La tercera no lo lleva: atarle un marcador que no tiene es HY093.'
    );

    //El grupo se convierte a texto SOLO, sin `HavingSegment` que le suprima el operador.
    $check(
        $helperAz !== '' && mb_strpos($helperAz, '$havingGroup->withAfterOperator(false)') !== false,
        'y el grupo apaga su operador de cola antes de convertirse a texto',
        'Sin esto queda un `AND` colgando delante del `ORDER BY`.'
    );

    //El log SMTP no vuelve al cliente por una ruta pública.
    $contacto = (string) @file_get_contents($raizSrc . '/app/controller/ContactFormsController.php');
    $check(
        $contacto !== '' && mb_strpos($contacto, "setValue('logMailer'") === false,
        'ContactForms: el log SMTP NO sale en la respuesta',
        'La ruta es pública y `SMTPDebug = 2` mete el banner del servidor en el log.'
    );
    echoTerminal(' ');

    //──── 13. La dirección de `custom_order` ────────────────────────────────────────────
    echoTerminal('[13/20]La dirección de `custom_order` se normaliza a ASC o DESC, y su desempate no se pierde');

    //Sin la normalización, la dirección de `custom_order` entra en el ORDER BY tal cual: es
    //SQL de quien la escriba. `$table = ''` evita depender de `setTablePrefixOnOrder()`.
    $ordenar = new \ReflectionMethod(\PiecesPHP\Core\Utilities\Helpers\DataTablesHelper::class, 'generateOrderBy');
    foreach ([
        ['DESC; DROP TABLE x', 'id DESC', 'una dirección con un DROP detrás sale como `DESC`'],
        ['asc', 'id ASC', 'una dirección en minúsculas sale como `ASC`'],
        ['DESC', 'id DESC', '`DESC` se queda como `DESC`'],
    ] as [$direccion, $esperado, $nombre]) {
        $obtenido = $ordenar->invokeArgs(null, [[], null, ['id' => $direccion], '']);
        $check($obtenido === $esperado, "custom_order: {$nombre}", 'obtenido: ' . var_export($obtenido, true));
    }

    //El desempate se da por puesto solo si su columna ya ordena, por nombre exacto: como subcadena, `id` se perdía al
    //ordenar por `userId` y la paginación repetía o saltaba filas (G7-12).
    $columnas = ['userId', 'paid', 'tbl.id', 'dateFormat'];
    foreach ([
        [0, ['id' => 'DESC'], 'userId ASC,id DESC', 'ordenar por `userId` conserva el desempate por `id`'],
        [1, ['id' => 'DESC'], 'paid ASC,id DESC', 'ordenar por `paid` conserva el desempate por `id`'],
        [2, ['id' => 'DESC'], 'tbl.id ASC', 'ordenar por `tbl.id` no duplica el desempate por `id`'],
        [2, ['tbl.id' => 'DESC'], 'tbl.id ASC', 'ordenar por `tbl.id` no duplica el desempate por `tbl.id`'],
        [3, ['date' => 'DESC'], 'dateFormat ASC,date DESC', 'ordenar por `dateFormat` conserva el desempate por `date`'],
    ] as [$columna, $desempate, $esperado, $nombre]) {
        $obtenido = $ordenar->invokeArgs(null, [$columnas, [['column' => $columna, 'dir' => 'asc']], $desempate, '']);
        $check($obtenido === $esperado, "custom_order: {$nombre}", 'obtenido: ' . var_export($obtenido, true));
    }
    echoTerminal(' ');

    //──── 14. Los listados paginados van por marcador ────────────────────────────────
    echoTerminal('[14/20]Los listados paginados (`PageQuery`) mandan la petición por marcador');

    //PageQuery ejecuta el SQL tal cual: sin valores ligados, lo que se interpole llega crudo.
    $tablaPaises = \PiecesPHP\App\Locations\Mappers\CountryMapper::PREFIX_TABLE . \PiecesPHP\App\Locations\Mappers\CountryMapper::TABLE;
    $contarDirecto = function (string $sql, array $valores = []): int {
        $sentencia = (new \PiecesPHP\Core\BaseModel())->prepare($sql);
        $sentencia->execute($valores);
        $filas = $sentencia->fetchAll(\PDO::FETCH_OBJ);
        $sentencia->closeCursor();
        return count($filas) > 0 ? (int) $filas[0]->total : 0;
    };
    try {
        $totalPaises = $contarDirecto("SELECT COUNT(id) AS total FROM {$tablaPaises}");
        $conA = $contarDirecto("SELECT COUNT(id) AS total FROM {$tablaPaises} WHERE name LIKE :patron", [':patron' => '%a%']);
        $consulta = new \PiecesPHP\Core\Pagination\PageQuery(
            "SELECT id FROM {$tablaPaises} WHERE name LIKE :patron AND id > :minimo",
            "SELECT COUNT(id) AS total FROM {$tablaPaises} WHERE name LIKE :patron",
            1, 3, 'total', [':patron' => '%a%', ':minimo' => 0]
        );
        $totalConsulta = $consulta->getTotal();
        $filasConsulta = $consulta->getResult();
        $check($totalPaises > 0, 'DISCRIMINANTE: la tabla de países tiene filas', "filas: {$totalPaises}");
        $check($totalConsulta === $conA, 'getTotal() liga su marcador y cuenta lo mismo que la consulta directa',
            "PageQuery: {$totalConsulta} · directa: {$conA}");
        $check(count($filasConsulta) === min(3, $conA), 'getResult() liga los suyos, y `:minimo`, que el conteo no lleva, no lo rompe',
            'filas: ' . count($filasConsulta));
        //`:p` no puede casar dentro de `:p1`: con una clave de más, PDO da HY093.
        $prefijo = new \PiecesPHP\Core\Pagination\PageQuery(
            "SELECT id FROM {$tablaPaises} WHERE id > :p1",
            "SELECT COUNT(id) AS total FROM {$tablaPaises} WHERE id > :p1",
            1, 1, 'total', [':p' => 999999999, ':p1' => 0]
        );
        $check($prefijo->getTotal() === $totalPaises, 'un marcador que es prefijo de otro (`:p` y `:p1`) no se liga de más');
    } catch (\Throwable $errorPageQuery) {
        $check(false, 'PageQuery con valores ligados se ejecuta contra la base', 'NO PUEDO EJECUTAR AQUÍ: ' . $errorPageQuery->getMessage());
    }

    //DOS CARGAS POR VÍA. La comilla suelta discrimina SIN FILAS: concatenada rompe el SQL, por
    //marcador es un dato. La otra, concatenada, cambiaría el resultado, y solo discrimina con filas.
    $cargaLike = "%') OR 1=1 OR ('";
    $cargaNotIn = 'x") AND 1=0 AND ("';
    $viaRechazo = function (string $nombre, callable $contar, string $carga, string $comilla, bool $esLista) use ($check): void {
        try {
            $conComilla = $contar($comilla);
            $todos = $contar(null);
            $check($esLista ? $conComilla === $todos : $conComilla <= $todos, "{$nombre}: una comilla suelta va como dato y no rompe el SQL",
                "sin filtro: {$todos} · con la comilla: {$conComilla}");
        } catch (\Throwable $errorComilla) {
            $check(false, "{$nombre}: una comilla suelta va como dato y no rompe el SQL", 'EXCEPCIÓN: ' . mb_substr($errorComilla->getMessage(), 0, 140));
            return;
        }
        try {
            $conCarga = $contar($carga);
        } catch (\Throwable $errorVia) {
            $check(false, "{$nombre}: la carga se toma literal", 'EXCEPCIÓN: ' . mb_substr($errorVia->getMessage(), 0, 140));
            return;
        }
        if ($todos === 0) {
            //SIN FILAS NO HAY VEREDICTO: la carga concatenada tampoco cambiaría nada.
            echoTerminal("   [NO DISCRIMINA] {$nombre}: la base local no tiene filas con las que la carga cambiaría el resultado");
            return;
        }
        $esperado = $esLista ? $todos : 0;
        $check($conCarga === $esperado, "{$nombre}: la carga se toma literal",
            "sin filtro: {$todos} · con la carga: {$conCarga} · tomada literal: {$esperado}");
    };
    $viaRechazo('publications · title', fn (?string $v): int => \Publications\Controllers\PublicationsController::_all(1, 50, null, null, null, $v)->totalElements(), $cargaLike, "'", false);
    $viaRechazo('publications · ignoreSlugs', fn (?string $v): int => \Publications\Controllers\PublicationsController::_all(1, 50, null, null, null, null, false, false, $v === null ? [] : [$v])->totalElements(), $cargaNotIn, 'x"', true);
    if (!$omitir('banner · title', $mBanner)) {
        $viaRechazo('banner · title', fn (?string $v): int => \PiecesPHP\BuiltIn\Banner\Controllers\BuiltInBannerController::_all(1, 50, null, $v)->totalElements(), $cargaLike, "'", false);
    }
    if (!$omitir('news · newsTitle', $mNews)) {
        $viaRechazo('news · newsTitle', fn (?string $v): int => \News\Controllers\NewsController::_all(1, 50, null, null, $v)->totalElements(), $cargaLike, "'", false);
    }
    if (!$omitir('news · ignoreSlugs', $mNews)) {
        $viaRechazo('news · ignoreSlugs', fn (?string $v): int => \News\Controllers\NewsController::_all(1, 50, null, null, null, false, false, $v === null ? [] : [$v])->totalElements(), $cargaNotIn, 'x"', true);
    }
    if (!$omitir('organizations · name', $mOrganizations)) {
        $viaRechazo('organizations · name', fn (?string $v): int => \Organizations\Controllers\OrganizationsController::_all(1, 50, null, $v)->totalElements(), $cargaLike, "'", false);
    }
    //EL GEOVISOR BUSCA EN DOS COLUMNAS con el mismo valor: dos comillas sueltas se emparejan y el SQL concatenado
    //seguiría siendo válido. `'(` no se empareja.
    if (!$omitir('geovisor · search (personas)', $mGeo, $mDirectory)) {
        $viaRechazo('geovisor · search (personas)', fn (?string $v): int => (new \Directory\Geo\PersonsGeoSource())->points(new \PiecesPHP\Geo\GeoQuery(null, 0, $v === null ? [] : ['search' => $v]))->total(), $cargaLike, "'(", false);
    }
    if (!$omitir('geovisor · search (organizaciones)', $mGeo, $mOrganizations)) {
        $viaRechazo('geovisor · search (organizaciones)', fn (?string $v): int => (new \Organizations\Geo\OrganizationsGeoSource())->points(new \PiecesPHP\Geo\GeoQuery(null, 0, $v === null ? [] : ['search' => $v]))->total(), $cargaLike, "'(", false);
    }

    //SIN BASE: la búsqueda del geovisor deja la comilla fuera del SQL y el valor en los reemplazos.
    if (!$omitir('geovisor · search, sin base', $mGeo)) {
        try {
            $grupoGeo = \PiecesPHP\Geo\GeoSourceSql::addSearch(new HavingSegment(), ['fullname', 'fullLocation'], $conComilla);
            $sqlGeo = $grupoGeo->toString();
            $check(mb_strpos($sqlGeo, "'") === false && in_array('%' . $conComilla . '%', array_values($grupoGeo->getReplacementValues()), true),
                'geovisor · search, sin base: la comilla queda FUERA del SQL y viaja en los reemplazos', $sqlGeo);
            $check(mb_substr_count($sqlGeo, ' OR ') === 1, 'geovisor · search, sin base: fullname y fullLocation siguen unidos con OR', $sqlGeo);
        } catch (\Throwable $errorGeo) {
            $check(false, 'geovisor · search, sin base: la comilla queda FUERA del SQL y viaja en los reemplazos', 'EXCEPCIÓN: ' . $errorGeo->getMessage());
        }
    }

    //DOCUMENTS: el listado filtra por estado. Un par clave-valor en `implode()` dejaba `WHERE 1`.
    $fuenteDocs = (string) @file_get_contents($raizSrc . '/app/classes/Documents/Controllers/DocumentsController.php');
    $check($fuenteDocs !== '' && mb_strpos($fuenteDocs, '"{$table}.status" => DocumentsMapper::STATUS_ACTIVE') === false
        && mb_strpos($fuenteDocs, '$critery = "{$table}.status = " . DocumentsMapper::STATUS_ACTIVE;') !== false,
        'documents, sin base: el estado del listado es un criterio, no un par clave-valor');
    if (!$omitir('documents · estado del listado', $mDocuments)) {
        try {
            $tablaDocs = \Documents\Mappers\DocumentsMapper::TABLE;
            $estadoActivo = \Documents\Mappers\DocumentsMapper::STATUS_ACTIVE;
            $docsActivos = $contarDirecto("SELECT COUNT(id) AS total FROM {$tablaDocs} WHERE status = {$estadoActivo}");
            $docsOtros = $contarDirecto("SELECT COUNT(id) AS total FROM {$tablaDocs} WHERE status != {$estadoActivo}");
            $docsListados = \Documents\Controllers\DocumentsController::_all(1, 1000)->totalElements();
            if ($docsOtros === 0) {
                //SIN INACTIVOS NO HAY VEREDICTO: `WHERE 1` y `WHERE status = 1` cuentan lo mismo.
                echoTerminal("   [NO DISCRIMINA] documents · estado: la base local no tiene documentos inactivos (activos: {$docsActivos}, listados: {$docsListados})");
            } else {
                $check($docsListados === $docsActivos, 'documents: el listado solo cuenta los activos',
                    "activos: {$docsActivos} · otros: {$docsOtros} · listados: {$docsListados}");
            }
        } catch (\Throwable $errorDocs) {
            $check(false, 'documents: el listado filtra por estado', 'EXCEPCIÓN: ' . $errorDocs->getMessage());
        }
    }
    echoTerminal(' ');

    //──── 15. escapeString() cede al marcador (ADR 0009) ─────────────────────────────
    echoTerminal('[15/20]Los usos de escapeString() van por marcador, y no reaparecen');

    //LA SONDA QUE DISCRIMINA sin tocar sql_mode: escapeString() hace stripslashes(), así que un valor
    //que existe, con una barra metida, sigue casando concatenado y deja de casar ligado.
    $conBarra = static fn (string $v): string => mb_substr($v, 0, 1) . '\\' . mb_substr($v, 1);
    $primera = function (string $sql): ?array {
        $sentencia = (new \PiecesPHP\Core\BaseModel())->prepare($sql);
        $sentencia->execute();
        $fila = $sentencia->fetch(\PDO::FETCH_ASSOC);
        $sentencia->closeCursor();
        return is_array($fila) ? $fila : null;
    };
    $sonda = function (string $nombre, string $sql, string $campo, callable $existe) use ($check, $conBarra, $primera): void {
        try {
            $fila = $primera($sql);
            $existe("O'Brien" . bin2hex(random_bytes(3)), $fila ?? []);
            $check(true, "{$nombre}: una comilla suelta va como dato y no rompe el SQL");
        } catch (\Throwable $e) {
            $check(false, "{$nombre}: una comilla suelta va como dato y no rompe el SQL", 'EXCEPCIÓN: ' . mb_substr($e->getMessage(), 0, 140));
            return;
        }
        $valor = $fila !== null ? (string) ($fila[$campo] ?? '') : '';
        if (mb_strlen($valor) < 2 || mb_strpos($valor, '\\') !== false) {
            //SIN FILAS NO HAY VEREDICTO: sin un valor que exista, las dos vías dicen «no existe».
            echoTerminal("   [NO DISCRIMINA] {$nombre}: la base local no tiene una fila con la que la barra cambie el resultado");
            return;
        }
        try {
            $exacto = $existe($valor, $fila);
            $alterado = $existe($conBarra($valor), $fila);
            $check($exacto === true && $alterado === false, "{$nombre}: el valor viaja literal, y con una barra metida ya no casa",
                'exacto: ' . var_export($exacto, true) . ' · con barra: ' . var_export($alterado, true));
        } catch (\Throwable $e) {
            $check(false, "{$nombre}: el valor viaja literal", 'EXCEPCIÓN: ' . mb_substr($e->getMessage(), 0, 140));
        }
    };
    $pais = \PiecesPHP\App\Locations\Mappers\CountryMapper::PREFIX_TABLE . \PiecesPHP\App\Locations\Mappers\CountryMapper::TABLE;
    $estado = \PiecesPHP\App\Locations\Mappers\StateMapper::PREFIX_TABLE . \PiecesPHP\App\Locations\Mappers\StateMapper::TABLE;
    $ciudad = \PiecesPHP\App\Locations\Mappers\CityMapper::PREFIX_TABLE . \PiecesPHP\App\Locations\Mappers\CityMapper::TABLE;
    $punto = \PiecesPHP\App\Locations\Mappers\PointMapper::PREFIX_TABLE . \PiecesPHP\App\Locations\Mappers\PointMapper::TABLE;
    $sonda('countries · isDuplicateName', "SELECT name FROM {$pais} LIMIT 1", 'name', fn (string $v, array $f): bool => \PiecesPHP\App\Locations\Mappers\CountryMapper::isDuplicateName($v, -1));
    $sonda('countries · isDuplicateCode', "SELECT code FROM {$pais} WHERE code IS NOT NULL AND code != '' LIMIT 1", 'code', fn (string $v, array $f): bool => \PiecesPHP\App\Locations\Mappers\CountryMapper::isDuplicateCode($v, -1));
    $sonda('states · isDuplicateName', "SELECT name, country FROM {$estado} LIMIT 1", 'name', fn (string $v, array $f): bool => \PiecesPHP\App\Locations\Mappers\StateMapper::isDuplicateName($v, (int) ($f['country'] ?? 0), -1));
    $sonda('states · isDuplicateCode', "SELECT code, country FROM {$estado} WHERE code IS NOT NULL AND code != '' LIMIT 1", 'code', fn (string $v, array $f): bool => \PiecesPHP\App\Locations\Mappers\StateMapper::isDuplicateCode($v, (int) ($f['country'] ?? 0), -1));
    $sonda('cities · isDuplicateName', "SELECT name, state FROM {$ciudad} LIMIT 1", 'name', fn (string $v, array $f): bool => \PiecesPHP\App\Locations\Mappers\CityMapper::isDuplicateName($v, (int) ($f['state'] ?? 0), -1));
    $sonda('cities · isDuplicateCode', "SELECT code, state FROM {$ciudad} WHERE code IS NOT NULL AND code != '' LIMIT 1", 'code', fn (string $v, array $f): bool => \PiecesPHP\App\Locations\Mappers\CityMapper::isDuplicateCode($v, (int) ($f['state'] ?? 0), -1));
    $sonda('points · isDuplicate', "SELECT name, city FROM {$punto} LIMIT 1", 'name', fn (string $v, array $f): bool => \PiecesPHP\App\Locations\Mappers\PointMapper::isDuplicate($v, (int) ($f['city'] ?? 0), -1));
    if (!$omitir('organizations · existsByNit', $mOrganizations)) {
        $sonda('organizations · existsByNit', 'SELECT nit FROM ' . \Organizations\Mappers\OrganizationMapper::TABLE . ' WHERE status != ' . \Organizations\Mappers\OrganizationMapper::DELETED . " AND nit IS NOT NULL AND nit != '' LIMIT 1", 'nit', fn (string $v, array $f): bool => \Organizations\Mappers\OrganizationMapper::existsByNit($v, -1, true));
    }
    if (!$omitir('news categories · existsByName', $mNews)) {
        $sonda('news categories · existsByName', 'SELECT name FROM ' . \News\Mappers\NewsCategoryMapper::TABLE . ' LIMIT 1', 'name', fn (string $v, array $f): bool => \News\Mappers\NewsCategoryMapper::existsByName($v, -1));
    }
    if (!$omitir('documents · existsByDocumentName', $mDocuments)) {
        $sonda('documents · existsByDocumentName', 'SELECT documentName FROM ' . \Documents\Mappers\DocumentsMapper::TABLE . ' WHERE status = ' . \Documents\Mappers\DocumentsMapper::STATUS_ACTIVE . ' LIMIT 1', 'documentName', fn (string $v, array $f): bool => \Documents\Mappers\DocumentsMapper::existsByDocumentName($v, -1, true));
    }
    $sonda('publication categories · existsByName', 'SELECT name FROM ' . \Publications\Mappers\PublicationCategoryMapper::TABLE . ' LIMIT 1', 'name', fn (string $v, array $f): bool => \Publications\Mappers\PublicationCategoryMapper::existsByName($v, -1));
    $sonda('publications · existsByTitle', 'SELECT title, category FROM ' . \Publications\Mappers\PublicationMapper::TABLE . ' WHERE status != ' . \Publications\Mappers\PublicationMapper::INACTIVE . ' LIMIT 1', 'title', fn (string $v, array $f): bool => \Publications\Mappers\PublicationMapper::existsByTitle($v, (int) ($f['category'] ?? 0), -1, true));
    //Sin el usuario de sistema: los listados lo excluyen a propósito (B14) y la sonda no discriminaría.
    $usuarios = 'SELECT username FROM ' . \PiecesPHP\UserSystem\ORM\UsersModel::TABLE . ' WHERE ' . \PiecesPHP\UserSystem\ORM\UsersModel::excludeSystemUserSQL() . ' LIMIT 1';
    $sonda('users · getBy', $usuarios, 'username', fn (string $v, array $f): bool => \PiecesPHP\UserSystem\ORM\UsersModel::getBy($v, 'username') !== null);
    $sonda('users · allByMultipleCriteries', $usuarios, 'username', fn (string $v, array $f): bool => !empty(\PiecesPHP\UserSystem\ORM\UsersModel::allByMultipleCriteries([['column' => 'username', 'value' => $v]])));
    $sonda('users · getByMultipleCriteries', $usuarios, 'username', fn (string $v, array $f): bool => \PiecesPHP\UserSystem\ORM\UsersModel::getByMultipleCriteries([['column' => 'username', 'value' => $v]]) !== null);
    if (!$omitir('system approvals · getByMultipleCriteries', $mApprovals)) {
        $sonda('system approvals · getByMultipleCriteries', 'SELECT referenceTable FROM ' . \SystemApprovals\Mappers\SystemApprovalsMapper::TABLE . ' LIMIT 1', 'referenceTable', fn (string $v, array $f): bool => \SystemApprovals\Mappers\SystemApprovalsMapper::getByMultipleCriteries([['column' => 'referenceTable', 'value' => $v]]) !== null);
    }

    //LA FUENTE, por tokens: una llamada es `escapeString` seguido de `(`, que no sea su definición.
    //El que queda está PARADO en #037 y #040 a la espera de decisión: no tiene segmento donde ir.
    $pendientes = [
        'app/core/psr4/PiecesPHP/Core/Utilities/Helpers/DataTablesHelper.php' => 1,
    ];
    $raizApp = rtrim(str_replace('\\', '/', basepath('')), '/');
    $llamadas = [];
    $archivos = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($raizApp . '/app', \FilesystemIterator::SKIP_DOTS));
    foreach ($archivos as $archivo) {
        $ruta = str_replace('\\', '/', (string) $archivo->getPathname());
        if (!str_ends_with($ruta, '.php') || mb_strpos($ruta, '/vendor/') !== false) {
            continue;
        }
        $fuente = (string) file_get_contents($ruta);
        if (mb_strpos($fuente, 'escapeString') === false) {
            continue;
        }
        $sig = array_values(array_filter(token_get_all($fuente), fn ($x) => !is_array($x) || !in_array($x[0], [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true)));
        foreach ($sig as $i => $x) {
            if (!is_array($x) || $x[0] !== \T_STRING || $x[1] !== 'escapeString' || ($sig[$i + 1] ?? null) !== '(') {
                continue;
            }
            $antes = $sig[$i - 1] ?? null;
            if (is_array($antes) && $antes[0] === \T_FUNCTION) {
                continue;
            }
            $llamadas[] = mb_substr($ruta, mb_strlen($raizApp) + 1) . ':' . $x[2];
        }
    }
    $porArchivo = [];
    foreach ($llamadas as $sitio) {
        $clave = explode(':', $sitio)[0];
        $porArchivo[$clave] = ($porArchivo[$clave] ?? 0) + 1;
    }
    ksort($porArchivo);
    ksort($pendientes);
    $fuera = array_diff_key($porArchivo, $pendientes);
    $check(count($fuera) === 0, 'fuente: ninguna llamada a escapeString() en src/app fuera de su definición y del sitio parado',
        count($fuera) === 0 ? count($llamadas) . ' llamadas, todas en los sitios parados' : 'fuera: ' . implode(', ', array_filter($llamadas, fn ($s) => array_key_exists(explode(':', $s)[0], $fuera))));
    $check($porArchivo === $pendientes, 'fuente: el parado es exactamente 1, en DataTablesHelper',
        implode(', ', $llamadas));
    echoTerminal(' ');

    //──── 16. Las etiquetas del SERVIDOR en literal hexadecimal (ADR 0009, T2 de #040)
    echoTerminal('[16/20]sqlStringLiteral(): las etiquetas del SERVIDOR entran en el SELECT sin depender de sql_mode');

    //Un SELECT sin tabla evalúa la expresión tal como sale de fieldsToSelect(), sin tocar sql_mode.
    $valorSQL = function (string $json, $clave): ?string {
        $claveSQL = is_int($clave) ? (string) $clave : "'" . str_replace("'", "''", (string) $clave) . "'";
        $sql = "SELECT JSON_UNQUOTE(JSON_EXTRACT(" . sqlStringLiteral($json) . ", CONCAT('$.', {$claveSQL}))) AS valor";
        $sentencia = (new \PiecesPHP\Core\BaseModel())->prepare($sql);
        $sentencia->execute();
        $fila = $sentencia->fetch(\PDO::FETCH_ASSOC);
        return $fila !== false ? ($fila['valor'] ?? null) : null;
    };

    //16a. El literal hexadecimal da la MISMA etiqueta que leer el array en PHP, para las once
    //fuentes de los seis mappers (T2 de #040).
    $fuentesEtiquetas = [
        'organizations · statuses' => [$mOrganizations, fn () => \Organizations\Mappers\OrganizationMapper::statuses()],
        'organizations · sizes' => [$mOrganizations, fn () => \Organizations\Mappers\OrganizationMapper::sizes()],
        'organizations · actionLines' => [$mOrganizations, fn () => \Organizations\Mappers\OrganizationMapper::actionLines()],
        'organizations · esalOptions' => [$mOrganizations, fn () => \Organizations\Mappers\OrganizationMapper::esalOptions()],
        'users · UserTypes labels' => [null, fn () => \PiecesPHP\UserSystem\UserTypes::labels()],
        'users · statusesForDisplayQuery' => [null, fn () => \PiecesPHP\UserSystem\ORM\UsersModel::statusesForDisplayQuery()],
        'banner · statuses' => [$mBanner, fn () => \PiecesPHP\BuiltIn\Banner\Mappers\BuiltInBannerMapper::statuses()],
        'news · statuses' => [$mNews, fn () => \News\Mappers\NewsMapper::statuses()],
        'system approvals · statuses' => [$mApprovals, fn () => \SystemApprovals\Mappers\SystemApprovalsMapper::statuses()],
        'publications · statuses' => [null, fn () => \Publications\Mappers\PublicationMapper::statuses()],
        'publications · visibilities' => [null, fn () => \Publications\Mappers\PublicationMapper::visibilities()],
    ];
    foreach ($fuentesEtiquetas as $nombre => [$modulo, $fuente]) {
        if ($modulo !== null && $omitir($nombre, $modulo)) {
            continue;
        }
        $opciones = $fuente();
        $primeraClave = array_key_first($opciones);
        if ($primeraClave === null) {
            $check(false, "{$nombre}: tiene al menos una etiqueta");
            continue;
        }
        $json = json_encode((object) $opciones, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
        try {
            $valor = $valorSQL($json, $primeraClave);
            $check($valor === $opciones[$primeraClave], "{$nombre}: el literal hexadecimal da la misma etiqueta que PHP",
                'clave: ' . var_export($primeraClave, true) . ' · SQL: ' . var_export($valor, true) . ' · PHP: ' . var_export($opciones[$primeraClave], true));
        } catch (\Throwable $e) {
            $check(false, "{$nombre}: el literal hexadecimal da la misma etiqueta que PHP", 'EXCEPCIÓN: ' . mb_substr($e->getMessage(), 0, 140));
        }
    }
    echoTerminal(' ');

    //16b. Etiqueta con comilla y barra invertida: SQL válido y el texto EXACTO.
    $etiquetaHostil = "O'Brien\\" . '"' . "();DROP";
    $jsonHostil = json_encode(['x' => $etiquetaHostil], \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
    try {
        $valorHostil = $valorSQL($jsonHostil, 'x');
        $check($valorHostil === $etiquetaHostil, 'una etiqueta con comilla y barra invertida da SQL válido y el texto exacto',
            'obtenido: ' . var_export($valorHostil, true));
    } catch (\Throwable $e) {
        $check(false, 'una etiqueta con comilla y barra invertida da SQL válido y el texto exacto', 'EXCEPCIÓN: ' . mb_substr($e->getMessage(), 0, 140));
    }

    //16c. SIN BASE: solo dígitos hexadecimales — no puede colar comilla ni barra, sea cual sea sql_mode.
    $expresionHostil = sqlStringLiteral($jsonHostil);
    $match = [];
    $tieneForma = preg_match("/^CONVERT\\(X'([0-9a-f]*)' USING utf8mb4\\)$/", $expresionHostil, $match) === 1;
    $check($tieneForma, 'sin base: sqlStringLiteral() tiene la forma CONVERT(X\'...\' USING utf8mb4)', $expresionHostil);
    $check($tieneForma && preg_match('/^[0-9a-f]*$/', $match[1]) === 1, 'sin base: la parte de datos son solo dígitos hexadecimales, sin comillas ni barras posibles');
    $check($tieneForma && hex2bin($match[1]) === $jsonHostil, 'sin base: los dígitos hexadecimales, decodificados, son el JSON exacto');
    $check(sqlStringLiteral('') === "''", "sqlStringLiteral('') es el literal vacío, sin CONVERT");
    echoTerminal(' ');

    //16d. Por variable, no por archivo: OrganizationMapper tiene un JSON_EXTRACT('{$json}'...) AJENO
    //(jsonExtractExistsMySQL(), fuera de #040) que un `mb_strpos` de archivo completo confundiría.
    $variablesPorArchivo = [
        'app/classes/PiecesPHP/UserSystem/ORM/UsersModel.php' => ['typesJSON', 'statusDisplayJSON'],
        'app/classes/PiecesPHP/BuiltIn/Banner/Mappers/BuiltInBannerMapper.php' => ['statusesJSON'],
        'app/classes/News/Mappers/NewsMapper.php' => ['statusesJSON'],
        'app/classes/SystemApprovals/Mappers/SystemApprovalsMapper.php' => ['statusesJSON'],
        'app/classes/Publications/Mappers/PublicationMapper.php' => ['statusesJSON', 'visibilitiesJSON'],
        'app/classes/Organizations/Mappers/OrganizationMapper.php' => ['statusesJSON', 'sizesJSON', 'actionLinesJSON', 'esalOptionsJSON'],
    ];
    $sinElViejo = [];
    $sinElNuevo = [];
    foreach ($variablesPorArchivo as $rutaRelativa => $variables) {
        $fuenteMapper = (string) @file_get_contents($raizApp . '/' . $rutaRelativa);
        foreach ($variables as $variable) {
            if ($fuenteMapper === '' || mb_strpos($fuenteMapper, "'{\${$variable}}'") !== false) {
                $sinElViejo[] = "{$rutaRelativa}::{$variable}";
            }
            if ($fuenteMapper === '' || mb_strpos($fuenteMapper, "sqlStringLiteral(\${$variable})") === false) {
                $sinElNuevo[] = "{$rutaRelativa}::{$variable}";
            }
        }
    }
    $check(count($sinElViejo) === 0, 'fuente: ninguna de las once variables *JSON se interpola ya entre comillas',
        count($sinElViejo) === 0 ? '11 variables, ninguna con el patrón viejo' : 'con el patrón viejo: ' . implode(', ', $sinElViejo));
    $check(count($sinElNuevo) === 0, 'fuente: las once pasan por sqlStringLiteral()',
        count($sinElNuevo) === 0 ? '11 variables, las 11 por sqlStringLiteral()' : 'sin sqlStringLiteral(): ' . implode(', ', $sinElNuevo));
    echoTerminal(' ');

    //──── 17. process(): el buscador va por marcador sin having_string (T3 de #045) ───
    echoTerminal('[17/20]process(): sin having_string, el buscador va por marcador; con contenido, sigue por cadena');

    //Una RequestRoute de verdad: `process()` valida el tipo, así que un doble no sirve.
    $peticionDataTables = function (string $termino): RequestRoute {
        $request = new RequestRoute(
            'GET',
            (new UriFactory())->createUri('http://localhost/datatables'),
            new Headers(),
            [],
            [],
            (new StreamFactory())->createStream('')
        );
        $conQuery = $request->withQueryParams([
            'draw' => 1,
            'start' => 0,
            'length' => 10,
            'columns' => [['searchable' => 'true'], ['searchable' => 'true']],
            'search' => ['value' => $termino, 'regex' => 'false'],
        ]);
        return $conQuery instanceof RequestRoute ? $conQuery : $request;
    };

    DataTablesHelper::setTablePrefixOnOrder(false);
    DataTablesHelper::setTablePrefixOnSearch(false);

    //17a. SIN having_string ni having_segment: el buscador va por marcador.
    $opcionesBase = [
        'select_fields' => ["{$tablaPaises}.*"],
        'columns_order' => ['name', 'code'],
        'mapper' => new \PiecesPHP\App\Locations\Mappers\CountryMapper(),
        'on_set_data' => fn ($e) => [$e->id],
    ];
    try {
        $resultado = DataTablesHelper::process(array_merge($opcionesBase, [
            'request' => $peticionDataTables($conComilla),
        ]));
        $valores = $resultado->getValues();
        $sqlEjecutado = DataTablesHelper::lastExecutedSQL()['main'] ?? '';
        $check(mb_strpos($sqlEjecutado, ':WH') !== false, 'sin having_string: el HAVING lleva un marcador (:WH…)', $sqlEjecutado);
        $check(mb_strpos($sqlEjecutado, $conComilla) === false, 'sin having_string: la comilla del buscador NO está en el SQL');
        $directo = $contarDirecto("SELECT COUNT(id) AS total FROM {$tablaPaises} WHERE UPPER(name) LIKE UPPER(:v) OR UPPER(code) LIKE UPPER(:v)", [':v' => "%{$conComilla}%"]);
        $check(($valores['recordsFiltered'] ?? null) === $directo, 'sin having_string: recordsFiltered cuadra con la cuenta directa',
            'proceso: ' . var_export($valores['recordsFiltered'] ?? null, true) . ' · directo: ' . $directo);
    } catch (\Throwable $e) {
        $check(false, 'sin having_string: el HAVING lleva un marcador (:WH…)', 'EXCEPCIÓN: ' . mb_substr($e->getMessage(), 0, 140));
        $check(false, 'sin having_string: la comilla del buscador NO está en el SQL');
        $check(false, 'sin having_string: recordsFiltered cuadra con la cuenta directa');
    }

    //17b. CON having_string CON CONTENIDO: sigue por cadena, sin marcador para el buscador.
    try {
        $resultado2 = DataTablesHelper::process(array_merge($opcionesBase, [
            'request' => $peticionDataTables($conComilla),
            'having_string' => '1=1',
        ]));
        $sqlEjecutado2 = DataTablesHelper::lastExecutedSQL()['main'] ?? '';
        $check(mb_strpos($sqlEjecutado2, '1=1') !== false, 'con having_string: el criterio fijo sigue en el SQL', $sqlEjecutado2);
        $check(mb_strpos($sqlEjecutado2, ':WH') === false, 'con having_string: el buscador NO lleva marcador (sigue por cadena)');
    } catch (\Throwable $e) {
        $check(false, 'con having_string: el criterio fijo sigue en el SQL', 'EXCEPCIÓN: ' . mb_substr($e->getMessage(), 0, 140));
        $check(false, 'con having_string: el buscador NO lleva marcador (sigue por cadena)');
    }
    echoTerminal(' ');

    //──── 18. Aprobaciones y LoginAttempts pasan su HAVING por marcador (#049) ─────────
    echoTerminal('[18/20] Aprobaciones y LoginAttempts: el HAVING va por marcador, y nadie pasa having_string');

    $peticionListado = function (array $query): RequestRoute {
        $request = new RequestRoute('GET', (new UriFactory())->createUri('http://localhost/datatables'), new Headers(), [], [], (new StreamFactory())->createStream(''));
        $conQuery = $request->withQueryParams($query);
        return $conQuery instanceof RequestRoute ? $conQuery : $request;
    };
    $havingDe = static fn (string $sql): string => (string) mb_substr($sql, (int) mb_strpos($sql, 'HAVING'));
    $previoUsuario = get_config('current_user');
    $previoGuardado = get_config('pcsphp_current_user_stored');
    try {
        //El usuario 1 existe en toda instalación. Su paquete no escribe: la fila TOTP ya la creó el arranque.
        set_config('current_user', (object) ['id' => 1]);
        getLoggedFrameworkUser(true);
        if (!$omitir('aprobaciones · dataTables', $mApprovals)) {
            $respuesta = (new \SystemApprovals\Controllers\SystemApprovalsController())->dataTables($peticionListado([
                'draw' => 1, 'start' => 0, 'length' => 10, 'elapsedDays' => '0',
                'columns' => array_fill(0, 4, ['searchable' => 'true']),
                'search' => ['value' => $conComilla, 'regex' => 'false'],
            ]), new \PiecesPHP\Core\Routing\ResponseRoute());
            $valores = json_decode((string) $respuesta->getBody(), true);
            $having = $havingDe(DataTablesHelper::lastExecutedSQL()['main'] ?? '');
            $check(mb_strpos($having, ':WH') !== false, 'aprobaciones: el HAVING lleva marcadores', $having);
            $check(mb_strpos($having, "'" . \PiecesPHP\UserSystem\ORM\UsersModel::TABLE . "'") === false && mb_strpos($having, "'" . \SystemApprovals\Mappers\SystemApprovalsMapper::STATUS_APPROVED . "'") === false,
                'aprobaciones: ni la tabla de usuarios ni APPROVED van como literal en el HAVING');
            $check(mb_strpos($having, $conComilla) === false, 'aprobaciones: la comilla del buscador no está en el HAVING');
            $check(is_int($valores['recordsFiltered'] ?? null), 'aprobaciones: la consulta se ejecuta y cuenta',
                'recordsFiltered: ' . var_export($valores['recordsFiltered'] ?? null, true));
        }

        foreach (['getAttempts' => 5, 'getLoggedUsers' => 5, 'getNotLoggedUsers' => 3] as $metodo => $columnas) {
            $resultado = \PiecesPHP\UserSystem\ORM\LoginAttemptsModel::$metodo($peticionListado([
                'draw' => 1, 'start' => 0, 'length' => 10,
                'columns' => array_fill(0, $columnas, ['searchable' => 'true']),
                'search' => ['value' => $conComilla, 'regex' => 'false'],
            ]));
            $having = $havingDe(DataTablesHelper::lastExecutedSQL()['main'] ?? '');
            $check(mb_strpos($having, ':WH') !== false && mb_strpos($having, $conComilla) === false,
                "login attempts · {$metodo}: el HAVING va por marcador, sin la comilla del buscador", $having);
        }
    } catch (\Throwable $e) {
        $check(false, 'aprobaciones y login attempts: los listados se ejecutan', 'EXCEPCIÓN: ' . mb_substr($e->getMessage(), 0, 200));
    } finally {
        set_config('current_user', $previoUsuario);
        set_config('pcsphp_current_user_stored', $previoGuardado);
    }

    //LA FUENTE, por tokens: 'having_string' => DENTRO de una llamada a DataTablesHelper::process().
    //processFromQuery() no tiene segmento y queda fuera; la vía de cadena sigue para los clones.
    $conCadena = [];
    $vistas = 0;
    $iterador = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($raizApp . '/app', \FilesystemIterator::SKIP_DOTS));
    foreach ($iterador as $archivo) {
        $ruta = str_replace('\\', '/', (string) $archivo->getPathname());
        if (!str_ends_with($ruta, '.php') || mb_strpos($ruta, '/vendor/') !== false || mb_strpos($ruta, '/local-tests/') !== false || str_ends_with($ruta, '/DataTablesHelper.php')) {
            continue;
        }
        $fuente = (string) file_get_contents($ruta);
        if (mb_strpos($fuente, 'DataTablesHelper') === false) {
            continue;
        }
        $sig = array_values(array_filter(token_get_all($fuente), fn ($x) => !is_array($x) || !in_array($x[0], [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true)));
        $dentro = false;
        $profundidad = 0;
        foreach ($sig as $i => $x) {
            if (!$dentro) {
                $anterior = $sig[$i - 1] ?? null;
                $clase = $sig[$i - 2] ?? null;
                $dentro = is_array($x) && $x[0] === \T_STRING && $x[1] === 'process' && ($sig[$i + 1] ?? null) === '('
                    && is_array($anterior) && $anterior[0] === \T_DOUBLE_COLON && is_array($clase) && str_ends_with($clase[1], 'DataTablesHelper');
                $vistas += $dentro ? 1 : 0;
                $profundidad = 0;
                continue;
            }
            if ($x === '(') {
                $profundidad++;
            } elseif ($x === ')' && --$profundidad === 0) {
                $dentro = false;
                continue;
            }
            $siguiente = $sig[$i + 1] ?? null;
            if (is_array($x) && $x[0] === \T_CONSTANT_ENCAPSED_STRING && trim($x[1], '\'"') === 'having_string' && is_array($siguiente) && $siguiente[0] === \T_DOUBLE_ARROW) {
                $conCadena[] = mb_substr($ruta, mb_strlen($raizApp) + 1) . ':' . $x[2];
            }
        }
    }
    //Sin llamadas vistas no hay veredicto: un instrumento ciego no puede pasar.
    $check($vistas > 0 && count($conCadena) === 0, 'fuente: ningún llamador de DataTablesHelper::process() en src/app pasa having_string',
        "{$vistas} llamadas vistas; " . (count($conCadena) === 0 ? 'ninguna con having_string' : 'con having_string: ' . implode(', ', $conCadena)));
    echoTerminal(' ');

    //──── 19. La búsqueda del usuario del OTP y los nombres de Forms, por marcador (#085) ──
    echoTerminal('[19/20] getUserDataByUsername() y existsByName(): el valor de la petición viaja como dato');

    try {
        //El usuario 1 existe en toda instalación: por nombre y por correo es la misma fila.
        $usuarioUno = \PiecesPHP\UserSystem\ORM\UsersModel::getBy(1);
        $check($usuarioUno !== null, 'el usuario 1 existe, como en toda instalación');
        if ($usuarioUno !== null) {
            $porNombre = \PiecesPHP\UserSystem\Authentication\OTPHandler::getUserDataByUsername((string) $usuarioUno->username);
            $porCorreo = \PiecesPHP\UserSystem\Authentication\OTPHandler::getUserDataByUsername((string) $usuarioUno->email);
            $check($porNombre !== null && (int) $porNombre->id === 1, 'getUserDataByUsername(): por nombre, el usuario 1');
            $check($porCorreo !== null && (int) $porCorreo->id === 1, 'getUserDataByUsername(): por correo, el mismo usuario 1');
        }
        foreach (["' OR '1'='1", "zz-no-existe\\", "{$conComilla}' OR ''='"] as $inyectado) {
            $check(\PiecesPHP\UserSystem\Authentication\OTPHandler::getUserDataByUsername($inyectado) === null,
                "DISCRIMINANTE: getUserDataByUsername() con «{$inyectado}» no devuelve ninguna fila, ni lanza");
        }
        $check(\PiecesPHP\UserSystem\Authentication\OTPHandler::getUserDataByUsername('zz-no-existe-' . bin2hex(random_bytes(4))) === null,
            'getUserDataByUsername(): un usuario inexistente da null');
        if (!$omitir('existsByName() de DocumentTypes y Categories', $mDocumentTypes, $mCategories)) {
            $check(\Forms\DocumentTypes\Mappers\DocumentTypesMapper::existsByName("' OR '1'='1") === false
                && \Forms\Categories\Mappers\CategoriesMapper::existsByName("' OR '1'='1") === false,
                'existsByName() de DocumentTypes y Categories: con la comilla, «no existe», sin error de SQL');
        }
    } catch (\Throwable $e) {
        $check(false, 'las búsquedas por marcador se ejecutan', 'EXCEPCIÓN: ' . mb_substr($e->getMessage(), 0, 200));
    }
    echoTerminal(' ');

    //──── 20. getByID() y existsByID() de cuatro mappers, por marcador (#241) ──────────────
    echoTerminal('[20/20] getByID() y existsByID() de Point, Documents, Categories y DocumentTypes van por WhereSegment');
    //El SQL lo arma y ejecuta el propio método estático: su modelo no sale. Se mira la FUENTE por tokens,
    //y el comportamiento con un id que existe y con uno que no.
    $cuerpoTokens = function (string $clase, string $metodo): array {
        $reflejo = new \ReflectionMethod($clase, $metodo);
        $lineas = file((string) $reflejo->getFileName());
        $cuerpo = implode('', array_slice(is_array($lineas) ? $lineas : [], $reflejo->getStartLine() - 1, $reflejo->getEndLine() - $reflejo->getStartLine() + 1));
        return array_values(array_filter(token_get_all('<?php ' . $cuerpo), fn($t) => !is_array($t) || !in_array($t[0], [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT, \T_OPEN_TAG], true)));
    };
    $porMarcador = function (array $tokens): bool {
        $texto = implode('', array_map(fn($t) => is_array($t) ? $t[1] : $t, $tokens));
        $interpolaId = false;
        foreach ($tokens as $t) {
            if (is_array($t) && in_array($t[0], [\T_ENCAPSED_AND_WHITESPACE, \T_CONSTANT_ENCAPSED_STRING], true) && preg_match('/\bid\s*=/', $t[1]) === 1) {
                $interpolaId = true;
            }
        }
        return str_contains($texto, "where(newWhereSegment([newWhereItem('id',WhereItem::EQUAL_OPERATOR,\$id)]))") && !$interpolaId;
    };
    $objetivos = [
        [\PiecesPHP\App\Locations\Mappers\PointMapper::class, ['getByID'], null],
        [\Documents\Mappers\DocumentsMapper::class, ['getByID', 'existsByID'], $mDocuments],
        [\Forms\Categories\Mappers\CategoriesMapper::class, ['getByID', 'existsByID'], $mCategories],
        [\Forms\DocumentTypes\Mappers\DocumentTypesMapper::class, ['getByID', 'existsByID'], $mDocumentTypes],
    ];
    try {
        foreach ($objetivos as [$clase, $metodos, $modulo]) {
            $corto = substr($clase, strrpos($clase, '\\') + 1);
            if ($modulo !== null && $omitir("{$corto}::getByID()/existsByID()", $modulo)) {
                continue;
            }
            foreach ($metodos as $metodo) {
                $check($porMarcador($cuerpoTokens($clase, $metodo)), "{$corto}::{$metodo}(): where() recibe WhereSegment con el id, sin cadena «id =»");
            }
            $modelo = $clase::model();
            $modelo->select('MIN(id) AS minimo, MAX(id) AS maximo')->execute();
            $filas = $modelo->result();
            $minimo = is_array($filas) && isset($filas[0]->minimo) ? (int) $filas[0]->minimo : 0;
            $maximo = is_array($filas) && isset($filas[0]->maximo) ? (int) $filas[0]->maximo : 0;
            $inexistente = $maximo + 1000;
            if ($minimo > 0) {
                $fila = $clase::getByID($minimo);
                $check(is_object($fila) && (int) $fila->id === $minimo, "{$corto}::getByID({$minimo}) devuelve esa fila");
                if (in_array('existsByID', $metodos, true)) {
                    $check($clase::existsByID($minimo) === true, "{$corto}::existsByID({$minimo}) es true");
                }
            } else {
                echoTerminal("      - {$corto}: tabla vacía en esta base; solo se prueba el id inexistente");
            }
            $check($clase::getByID($inexistente) === null, "{$corto}::getByID({$inexistente}) da null");
            if (in_array('existsByID', $metodos, true)) {
                $check($clase::existsByID($inexistente) === false, "{$corto}::existsByID({$inexistente}) es false");
            }
        }
    } catch (\Throwable $e) {
        $check(false, 'getByID()/existsByID() se ejecutan', 'EXCEPCIÓN: ' . mb_substr($e->getMessage(), 0, 200));
    }
    echoTerminal(' ');

    //──── Balance ───────────────────────────────────────────────────────────────────────
    echoTerminal(str_repeat('=', 80));
    echoTerminal(" BALANCE FINAL: {$passed}/" . ($passed + $failed) . " PASADAS ");
    echoTerminal(str_repeat('=', 80));
    echoTerminal('');
    echoTerminal('[TEST:SqlPlaceholders] Suite finalizada.', true, "\r\n", $failed === 0 ? '32' : '31');
    echoTerminal('');

    return [
        'success' => $failed === 0,
        'message' => $failed === 0
            ? "El valor de búsqueda viaja como dato ({$passed} comprobaciones)."
            : "{$failed} comprobaciones fallaron.",
    ];

})->setDescription($cliTaskDescription)->setEffects([CliActions::EFFECT_NONE])->register();
