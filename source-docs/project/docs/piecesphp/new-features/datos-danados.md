# Textos ilegibles y datos dañados

Dos piezas para que un texto mal codificado no estropee un registro, y para que uno ya dañado no tumbe una pantalla. El framework las usa en sus módulos; en los tuyos, esto es lo que hay que hacer.

## Un envío con un texto que no se puede leer se rechaza

Toda petición que envía datos (`POST`, `PUT`, `PATCH`, `DELETE`) pasa por `PiecesPHP\Core\Http\Utf8InputMiddleware`. Si el cuerpo, la consulta o los parámetros de la dirección traen un texto que no es UTF-8, la respuesta es `400` y tu controlador no llega a ejecutarse. Una visita (`GET`) nunca se rechaza por esto.

- A quien envía datos con JavaScript o JSON le llega `{"success": false, "error": "INVALID_TEXT_ENCODING", "message": "…", "field": "…"}`. A los demás, la página de error 400.
- No tienes que hacer nada para que se aplique a tus rutas. No mira los archivos subidos, las cabeceras ni las cookies.

### Si tu módulo pide o cambia contraseñas

Decláralo donde registras sus rutas. Una contraseña que se **compara** con la guardada no se mira, para que nadie se quede fuera; una **nueva** se rechaza con un mensaje que lo explica.

```php
use PiecesPHP\Core\Http\Utf8InputMiddleware;

//El nombre de la ruta, los campos que se comparan y los que se guardan.
Utf8InputMiddleware::passwordFields('mi-modulo-cambiar-clave', ['clave-actual'], ['clave-nueva', 'clave-nueva-2']);
```

Una segunda llamada para la misma ruta sustituye a la primera. Las pruebas del framework fallan si un archivo compara o guarda contraseñas sin declararlo; si en el tuyo no aplica, escribe encima de la línea `//CAMPO-DE-CONTRASEÑA: <motivo>`.

### Si tu ruta contesta ella a un JSON que no se puede analizar

Es el caso de un protocolo con su propio formato de error. Declárala con `Utf8InputMiddleware::answersMalformedJson('mi-ruta')`; lo demás se sigue mirando.

## Una fila con los datos adicionales dañados

Los mapper de `EntityMapperExtensible` guardan sus traducciones y otras propiedades juntas, en la columna `meta`. Con el trait `PiecesPHP\Core\Database\ReadableMetaColumn`, una fila dañada se lee con lo que se pueda, lo demás toma su valor por omisión, y el siguiente guardado la deja entera. Leer no escribe nada.

```php
use PiecesPHP\Core\Database\EntityMapperExtensible;
use PiecesPHP\Core\Database\ReadableMetaColumn;

class MiMapper extends EntityMapperExtensible
{
    use ReadableMetaColumn;

    const TABLE = 'mi_tabla';

    //…
}
```

- El mapper necesita su constante `TABLE` y su propiedad `$translatableProperties`.
- Si conviertes filas a mapper a mano (`objectToMapper()`), sustituye el bucle que recorre `meta` por `self::fillMeta($mapper, $value)`. Devuelve los nombres de las propiedades que ha puesto.
- Una propiedad que se guarda por su id (un usuario, por ejemplo) se nombra en `metaReferences()`.
- Si «no se puede leer» no significa lo mismo que «no está», dilo en `metaWhenUnreadable()`. Noticias lo usa para que una noticia ilegible cuente como borrador y no se publique.
- El registro de errores recibe un aviso al día por mapper, con cuántas filas hay así y nunca cuáles.
- *Sin verificar:* en MySQL, una columna `meta` que no sea JSON podría hacer fallar la propia consulta de un listado. Está medido en MariaDB.
