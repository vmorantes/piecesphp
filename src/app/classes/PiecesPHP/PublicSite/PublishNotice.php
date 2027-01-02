<?php

/**
 * PublishNotice.php
 */

namespace PiecesPHP\PublicSite;

use PiecesPHP\PublicSite\Panel\SiteDesignLang;

/**
 * PublishNotice - Un aviso de la publicación del diseño (ADR 0110): un código y sus datos. La tarea lo guarda así en la carpeta de
 * estado y el panel lo traduce al enseñarlo; la terminal lo dice en español. Los datos pueden traer nombres de fuera: escapa la vista.
 *
 * @package     PiecesPHP\PublicSite
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class PublishNotice
{

    /** Lo que se guardó y no se entiende: el código de otra versión, o la frase de cuando no había códigos. */
    const UNKNOWN = 'unknown';

    /** Lo que se guarda de cada dato. */
    const DATA_LENGTH = 300;

    /**
     * @param string $code
     * @param array<int,string|PublishNotice> $data
     */
    private function __construct(public readonly string $code, private readonly array $data)
    {
    }

    /**
     * @param string $code Uno de text()
     * @param string|PublishNotice ...$data Uno por cada %s de su texto
     * @return self
     * @throws \LogicException Si no existe o los datos no son los suyos
     */
    public static function make(string $code, string|PublishNotice ...$data): self
    {
        if (!self::fits($code, count($data))) {
            throw new \LogicException("El aviso «{$code}» no existe, o no lleva " . count($data) . ' dato(s).');
        }
        return new self($code, array_values($data));
    }

    /**
     * Un aviso guardado. Lo que no se entienda, también la frase entera que se guardaba antes, sale como el genérico.
     *
     * @param mixed $stored
     * @param bool $isNested
     * @return self
     */
    public static function fromStored(mixed $stored, bool $isNested = false): self
    {
        $code = is_array($stored) ? ($stored['code'] ?? null) : null;
        $raw = is_array($stored) ? ($stored['data'] ?? null) : null;
        if (!is_string($code) || !is_array($raw) || !self::fits($code, count($raw))) {
            return new self(self::UNKNOWN, []);
        }
        $data = [];
        foreach ($raw as $value) {
            if (!is_string($value) && ($isNested || !is_array($value))) {
                return new self(self::UNKNOWN, []);
            }
            $data[] = is_string($value) ? $value : self::fromStored($value, true);
        }
        return new self($code, $data);
    }

    /**
     * Con la forma en que se guarda.
     *
     * @return array{code:string,data:array<int,string|array{code:string,data:array<int,mixed>}>}
     */
    public function toArray(): array
    {
        return ['code' => $this->code, 'data' => array_map(fn (string|PublishNotice $value): string|array => is_string($value) ? self::shortened(mb_scrub($value, 'UTF-8')) : $value->toArray(), $this->data)];
    }

    /**
     * Para la terminal, el registro de errores y el diseñador.
     *
     * @return string
     */
    public function spanish(): string
    {
        return vsprintf((string) self::text($this->code, true), array_map(fn (string|PublishNotice $value): string => is_string($value) ? $value : $value->spanish(), $this->data));
    }

    /**
     * En el idioma del panel. Sin escapar.
     *
     * @return string
     */
    public function translated(): string
    {
        return vsprintf((string) self::text($this->code, false), array_map(fn (string|PublishNotice $value): string => is_string($value) ? $value : $value->translated(), $this->data));
    }

    /**
     * El texto de un código: un %s por dato, y ningún otro «%». Va aquí, y no en una constante, para que el mapa del código sepa qué textos
     * se piden: say() se resuelve en quien la llama, y con la clave en una variable no.
     *
     * @param string $code
     * @param bool $isSpanish Si no, en el idioma del panel
     * @return string|null null si no existe
     */
    private static function text(string $code, bool $isSpanish): ?string
    {
        return match ($code) {
            self::UNKNOWN => self::say('La tarea dejó un aviso que esta pantalla no conoce. Quien mantiene el servidor puede ver qué pasa con la orden public-site-inbox check=yes.', $isSpanish),
            'text' => '%s',
            'off' => self::say('La publicación del diseño está apagada.', $isSpanish),
            'folders-overlap' => self::say('$config[\'public_site_publish\'] no vale: inbox y state son la misma carpeta, o una está dentro de la otra. No se publica nada hasta corregirlo en app/config/config.php.', $isSpanish),
            'folders-on-site' => self::say('$config[\'public_site_publish\'] no vale: %s está en app/view o en statics/, o las contiene. No se publica nada hasta corregirlo en app/config/config.php.', $isSpanish),
            'crowded' => self::say('La carpeta de la que se recoge tiene demasiados archivos y no se ven todos: puede haber algo en la cola que no se recoge. Quita de ella lo que no sea del diseño.', $isSpanish),

            'inbox-link' => self::say('La carpeta vigilada es un enlace simbólico: %s. Pon una carpeta normal en su lugar.', $isSpanish),
            'inbox-closed' => self::say('No se puede escribir en la carpeta vigilada, %s. Corrige sus permisos: tienen que poder escribir en ella el usuario de la web y el dueño de los archivos.', $isSpanish),
            'inbox-missing' => self::say('Falta la carpeta vigilada, %s, y no se puede crear. Créala, o corrige los permisos de %s.', $isSpanish),
            'inbox-open' => self::say('No se publica nada: en la carpeta vigilada, %s, puede escribir cualquier usuario del servidor. Antes de corregirlo, mira lo que hay en ella y quita lo que no reconozcas: lo que quede se publicará en la pasada siguiente. Pasa el guion de permisos, o deja la carpeta en modo 2770 con el grupo de la web.', $isSpanish),
            'inbox-parent-open' => self::say('No se publica nada: en la carpeta que contiene a la vigilada, %s, puede escribir cualquier usuario del servidor, y podría cambiarla por otra. Antes de corregirlo, si la vigilada ya existe, mira lo que hay en ella y quita lo que no reconozcas: lo que quede se publicará en la pasada siguiente. Pasa el guion de permisos, o deja la carpeta en modo 2770 con el grupo de la web o, si es una carpeta común del servidor, pon la vigilada en otro sitio.', $isSpanish),
            'inbox-parent-group' => self::say('No se publica nada: en la carpeta que contiene a la vigilada, %s, puede escribir otro grupo, y podría cambiarla por otra. Antes de corregirlo, si la vigilada ya existe, mira lo que hay en ella y quita lo que no reconozcas: lo que quede se publicará en la pasada siguiente. Quita a ese grupo la escritura en la que la contiene (modo 755), o, si es el de la web, dásela también en la vigilada (modo 2770).', $isSpanish),
            'inbox-not-created' => self::say('No se pudo crear la carpeta vigilada.', $isSpanish),
            'state-unreadable' => self::say('La web no puede leer la carpeta de estado, %s. Pasa el guion de permisos: la tiene que leer el grupo de la web, y no escribir.', $isSpanish),

            'folder-link' => self::say('La carpeta del diseñador es un enlace simbólico: %s. Pon una carpeta normal en su lugar.', $isSpanish),
            'folder-closed' => self::say('No se puede leer y escribir en la carpeta del diseñador, %s. Corrige sus permisos: además de quien sube, tiene que poder escribir en ella el dueño de los archivos del sitio.', $isSpanish),
            'folder-open' => self::say('No se recoge nada de la carpeta del diseñador, %s: puede escribir en ella cualquier usuario del servidor. Antes de corregirlo, mira lo que hay en ella y quita lo que no reconozcas: lo que quede se publicará en la pasada siguiente. Quítale ese permiso (modo 2770).', $isSpanish),
            'folder-parent-open' => self::say('No se recoge nada de la carpeta del diseñador: en la que la contiene, %s, puede escribir cualquier usuario del servidor, y podría cambiarla por otra. Antes de corregirlo, mira lo que hay en la del diseñador y quita lo que no reconozcas: lo que quede se publicará en la pasada siguiente. Quítale ese permiso (modo 755) o, si es una carpeta común del servidor, usa otra.', $isSpanish),
            'folder-parent-group' => self::say('No se recoge nada de la carpeta del diseñador: en la que la contiene, %s, puede escribir otro grupo, y podría cambiarla por otra. Antes de corregirlo, mira lo que hay en la del diseñador y quita lo que no reconozcas: lo que quede se publicará en la pasada siguiente. Quita la escritura del grupo (modo 755).', $isSpanish),
            'folder-missing' => self::say('Falta la carpeta del diseñador, %s: la crea quien lleva el servidor.', $isSpanish),
            'folder-changed' => self::say('No se pudo entrar en la carpeta del diseñador, %s, o la cambiaron por otra. No se recoge nada de ella.', $isSpanish),
            'sftp-relative' => self::say('$config[\'public_site_publish\'][\'sftp\'] no vale: %s tiene que ser una ruta absoluta. No se recoge nada de ella; lo del panel sigue funcionando.', $isSpanish),
            'sftp-missing' => self::say('$config[\'public_site_publish\'][\'sftp\'] no vale: %s no existe: la crea quien lleva el servidor. No se recoge nada de ella; lo del panel sigue funcionando.', $isSpanish),
            'sftp-link' => self::say('$config[\'public_site_publish\'][\'sftp\'] no vale: %s lleva un enlace simbólico, o no es su ruta exacta: escribe la real, %s. No se recoge nada de ella; lo del panel sigue funcionando.', $isSpanish),
            'sftp-inside' => self::say('$config[\'public_site_publish\'][\'sftp\'] no vale: %s está dentro de la aplicación, o la contiene, y ahí la web podría ejecutar lo que se suba. No se recoge nada de ella; lo del panel sigue funcionando.', $isSpanish),
            'sftp-crossed' => self::say('$config[\'public_site_publish\'][\'sftp\'] no vale: %s se cruza con inbox o con state. No se recoge nada de ella; lo del panel sigue funcionando.', $isSpanish),
            'sftp-served' => self::say('$config[\'public_site_publish\'][\'sftp\'] no vale: %s está en una carpeta que suele publicar el servidor web. No se recoge nada de ella; lo del panel sigue funcionando.', $isSpanish),

            'no-file' => self::say('No llegó ningún archivo.', $isSpanish),
            'too-heavy' => self::say('El .zip pesa más de %s.', $isSpanish),
            'not-zip' => self::say('El archivo no es un .zip.', $isSpanish),
            'not-queued' => self::say('No se pudo dejar el .zip en la cola: revisa el espacio libre y los permisos de la carpeta vigilada.', $isSpanish),
            'version-gone' => self::say('Esa versión no está en el historial, o su .zip ya no se guarda.', $isSpanish),
            'request-not-queued' => self::say('No se pudo dejar la petición en la cola: revisa el espacio libre y los permisos de la carpeta vigilada.', $isSpanish),
            'queue-full' => self::say('Ya hay demasiadas publicaciones en cola: espera a que la tarea del servidor las procese.', $isSpanish),
            'queued' => self::say('En cola: la tarea del servidor lo comprueba y lo publica.', $isSpanish),

            'history-broken' => self::say('El historial de la publicación del diseño estaba roto: se ha apartado como %s y se empieza otro.', $isSpanish),
            'pass-stopped' => self::say('La pasada se paró: %s.', $isSpanish),
            'not-received' => self::say('No se pudo recoger «%s»: %s. Sigue en la cola.', $isSpanish),
            'restless' => self::say('La carpeta del diseñador cambia mientras se copia: van %s pasadas seguidas.', $isSpanish),
            'result-not-left' => self::say('No se pudo dejar el resultado de «%s» en la carpeta del diseñador.', $isSpanish),
            'strays' => self::say('En la carpeta del panel hay %s cosa(s) que no dejó el panel: no se recogen ni se borran. Un diseño se sube desde el panel o a la carpeta del diseñador.', $isSpanish),
            'ignored' => self::say('En la carpeta del diseñador no hay ningún .zip ni páginas sueltas, y lo que hay no se recoge: %s. Que suba el .zip, o el contenido de su carpeta site/.', $isSpanish),
            'ignored-site' => self::say('El diseñador subió la carpeta site/ entera, y así no se recoge. Sube el contenido de site/, no la carpeta.', $isSpanish),
            'ignored-not-told' => self::say('No se pudo dejar ese aviso en la carpeta del diseñador: revisa el espacio libre y sus permisos.', $isSpanish),

            'and-more' => self::say('%s y %s más', $isSpanish),
            //Los motivos: van dentro de otro aviso, sin mayúscula ni punto final.
            'lock-failed' => self::say('no se pudo abrir el candado de la carpeta de estado', $isSpanish),
            'write-failed' => self::say('no se pudo escribir %s en la carpeta de estado', $isSpanish),
            'history-stuck' => self::say('el historial está roto y no se pudo apartar', $isSpanish),
            'state-not-created' => self::say('no se pudo crear la carpeta de estado', $isSpanish),
            'state-not-closed' => self::say('no se pudo cerrar la carpeta de estado a los demás usuarios', $isSpanish),
            'work-not-ready' => self::say('no se pudo preparar la carpeta de trabajo, dentro de la de estado; mira sus permisos y el espacio libre del servidor', $isSpanish),
            'temporary-not-ready' => self::say('no se pudo preparar una carpeta temporal; mira el espacio libre del servidor', $isSpanish),
            'not-copied' => self::say('no se pudo copiar a la carpeta de trabajo; mira el espacio libre del servidor', $isSpanish),
            'version-not-copied' => self::say('no se pudo copiar esa versión a la carpeta de trabajo; mira el espacio libre del servidor', $isSpanish),
            'not-discarded' => self::say('no se puede quitar de su carpeta, y se publicaría una vez por minuto; corrige sus permisos', $isSpanish),
            'not-entered' => self::say('no se pudo entrar en la carpeta, o la cambiaron por otra', $isSpanish),
            'folder-lost' => self::say('la carpeta del diseñador ya no vale', $isSpanish),
            //El de otra pieza no se traduce: va citado, para que en otro idioma se vea que son sus palabras.
            'unexpected' => self::say('un fallo inesperado: «%s»', $isSpanish),
            default => null,
        };
    }

    /**
     * @param string $text En español, que es la clave de Panel/lang
     * @param bool $isSpanish
     * @return string
     */
    private static function say(string $text, bool $isSpanish): string
    {
        return $isSpanish ? $text : __(SiteDesignLang::LANG_GROUP, $text);
    }

    /**
     * @param string $value
     * @return string
     */
    private static function shortened(string $value): string
    {
        return mb_strlen($value) > self::DATA_LENGTH ? mb_substr($value, 0, self::DATA_LENGTH - 1) . '…' : $value;
    }

    /**
     * @param string $code
     * @param int $count
     * @return bool
     */
    private static function fits(string $code, int $count): bool
    {
        $text = self::text($code, true);
        return $text !== null && substr_count($text, '%s') === $count;
    }
}
