<?php

/**
 * DesignerKit.php
 */

namespace PiecesPHP\PublicSite;

/**
 * DesignerKit - Lo generado de la carpeta del diseñador, con la misma regla que kit/pcs/check.js (CHECK.html):
 * parts/parts.js, pcs/rules.js, data/<recurso>.js y la huella de pcs.json. Mismos bytes en PHP y en el navegador, para
 * que exportar e importar sin cambios no cambie nada.
 *
 * @package     PiecesPHP\PublicSite
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class DesignerKit
{

    const KIT_DIRECTORY = __DIR__ . '/kit';

    /** Lo oculto (también site/.pcs/): ni se importa ni entra en `files` de pcs.json (HIDDEN de check.js). */
    const HIDDEN_PATTERN = '#(^|/)(\.|__MACOSX(/|$)|Thumbs\.db$|desktop\.ini$)#i';

    /** En el paquete, el sitio del diseñador; todo lo demás es del kit o de su agente. */
    const SITE_DIRECTORY = 'site';

    /** El lector de la vista previa, dentro de site/. */
    const READER_DIRECTORY = '.pcs';

    /** Relativas a site/. */
    const PARTS_SCRIPT = 'parts/parts.js';
    const RULES_SCRIPT = '.pcs/rules.js';
    const RULES_DATA = '.pcs/rules.json';

    const JSON_FLAGS = \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_LINE_TERMINATORS | \JSON_THROW_ON_ERROR;

    /**
     * Un valor como lo escribe literal() de check.js: listas en una línea, objetos con tabuladores.
     *
     * @param mixed $value
     * @param int $depth
     * @return string
     */
    public static function literal(mixed $value, int $depth = 0): string
    {
        if (is_array($value) && array_is_list($value) && $value !== []) {
            return '[' . implode(', ', array_map(fn (mixed $item): string => self::literal($item, $depth), $value)) . ']';
        }
        if (is_array($value)) {
            if ($value === []) {
                return '{}';
            }
            $inner = str_repeat("\t", $depth + 1);
            $lines = [];
            foreach ($value as $key => $item) {
                $lines[] = $inner . json_encode((string) $key, self::JSON_FLAGS) . ': ' . self::literal($item, $depth + 1);
            }
            return "{\n" . implode(",\n", $lines) . "\n" . str_repeat("\t", $depth) . '}';
        }
        return json_encode($value, self::JSON_FLAGS);
    }

    /**
     * pcs/rules.js, desde unas reglas; sin ellas, las del kit (kit/pcs/rules.js). La exportación le pasa las que valen.
     *
     * @param array<string,mixed>|null $rules
     * @return string
     */
    public static function rulesScript(?array $rules = null): string
    {
        return "/* Generado desde pcs/rules.json por CHECK.html (o por la exportación). No se edita a mano. */\nwindow.PCS_RULES = " . self::literal($rules ?? MarkRules::kitRules()) . "\n";
    }

    /**
     * site/.pcs/rules.json del paquete: las reglas que valen (MarkRules::rules()), las del kit y las del proyecto.
     *
     * @param array<string,mixed>|null $rules
     * @return string
     */
    public static function rulesJson(?array $rules = null): string
    {
        $rules ??= MarkRules::rules();
        //Sin nada del proyecto, el archivo del kit tal cual: los mismos bytes que antes de que el proyecto pudiera ampliarlo.
        if ($rules === MarkRules::kitRules() && is_file(MarkRules::RULES_FILE)) {
            return (string) file_get_contents(MarkRules::RULES_FILE);
        }
        return json_encode($rules, self::JSON_FLAGS | \JSON_PRETTY_PRINT) . "\n";
    }

    /**
     * Los scripts de vista previa de las marcas del proyecto, como van en site/.pcs/.
     *
     * @return array<string,string> Ruta relativa a site/.pcs/ => ruta absoluta del script
     */
    public static function previewScripts(): array
    {
        $files = [];
        foreach (MarkRegistry::previewScripts() as $mark => $script) {
            $files[MarkRules::PREVIEW_DIRECTORY . "/{$mark}.js"] = $script;
        }
        return $files;
    }

    /**
     * El lector que la exportación pondría hoy en site/.pcs/, como huellas: los archivos del kit, las reglas en sus dos formas
     * y los scripts de vista previa del proyecto. El kit no lleva número de versión: su versión es esta huella.
     *
     * @param string|null $kitDirectory null, el kit del framework
     * @return array<string,string> Ruta relativa a site/.pcs/ => sha256, con las claves ordenadas
     */
    public static function readerHashes(?string $kitDirectory = null): array
    {
        $kitDirectory = rtrim($kitDirectory ?? self::KIT_DIRECTORY, '/');
        $hashes = [];
        foreach (SiteExporter::READER_SOURCES as $candidate) {
            if (is_file("{$kitDirectory}/{$candidate}/pcs.js")) {
                foreach (PublicSite::filesIn("{$kitDirectory}/{$candidate}") as $relative) {
                    $hashes[$relative] = (string) hash_file('sha256', "{$kitDirectory}/{$candidate}/{$relative}");
                }
                break;
            }
        }
        $rules = MarkRules::rules();
        $prefix = strlen(self::READER_DIRECTORY) + 1;
        $hashes[substr(self::RULES_DATA, $prefix)] = hash('sha256', self::rulesJson($rules));
        $hashes[substr(self::RULES_SCRIPT, $prefix)] = hash('sha256', self::rulesScript($rules));
        foreach (self::previewScripts() as $relative => $script) {
            $hashes[$relative] = (string) hash_file('sha256', $script);
        }
        ksort($hashes, \SORT_STRING);
        return $hashes;
    }

    /**
     * parts/parts.js, desde el HTML de cada parte, los nombres de las páginas, los recursos registrados y sus fichas.
     *
     * @param array<string,string> $parts Nombre => HTML
     * @param string[] $pages
     * @param array<string,string> $records Recurso => la página que es su ficha
     * @return string
     */
    public static function partsScript(array $parts, array $pages, array $records = []): string
    {
        ksort($parts, \SORT_STRING);
        sort($pages, \SORT_STRING);
        $lines = ['/* Generado por CHECK.html desde la carpeta parts/. No se edita a mano: se cambia parts/<nombre>.html y se vuelve a comprobar. */', 'window.PCS_PARTS = {'];
        $names = array_keys($parts);
        foreach ($names as $index => $name) {
            $lines[] = "\t" . json_encode((string) $name, self::JSON_FLAGS) . ': ' . json_encode($parts[$name], self::JSON_FLAGS) . ($index < count($names) - 1 ? ',' : '');
        }
        $lines[] = '}';
        $lines[] = 'window.PCS_PAGES = ' . ($pages === [] ? '[]' : self::literal($pages));
        //Los recursos con data/<recurso>.js (los de dataScripts()): la vista previa los carga antes que los scripts del diseñador.
        $resources = array_map('strval', array_keys(ResourceRegistry::all()));
        sort($resources, \SORT_STRING);
        $lines[] = 'window.PCS_RESOURCES = ' . ($resources === [] ? '[]' : self::literal($resources));
        ksort($records, \SORT_STRING);
        $lines[] = 'window.PCS_RECORDS = ' . self::literal($records);
        $lines[] = 'window.PCS_PARTS_INFO = { "formatVersion": ' . json_encode(MarkRules::formatVersion()) . ' }';
        return implode("\n", $lines) . "\n";
    }

    /**
     * Los data/<recurso>.js de todos los recursos registrados. Las páginas son para el buscador de fábrica (data/search.js), que
     * las lleva como ejemplos; sin ellas, solo los de sus demás fuentes.
     *
     * @param string|null $pagesDirectory
     * @param string $partsDirectory
     * @param bool $packaged Si $pagesDirectory es site/ de un paquete (PublicSite::pageFiles())
     * @return array<string,string> Ruta relativa => contenido
     */
    public static function dataScripts(?string $pagesDirectory = null, string $partsDirectory = '', bool $packaged = true): array
    {
        $files = [];
        foreach (ResourceRegistry::all() as $name => $contract) {
            $files["data/{$name}.js"] = $contract === SiteSearch::contract() ? SiteSearch::exampleScript($pagesDirectory, $partsDirectory, $packaged) : $contract->exampleScript();
        }
        return $files;
    }

    /**
     * pcs.json (formato común con check.js): `files`, la huella sha256 de lo del diseñador en site/ (sin lo oculto ni
     * site/.pcs/), y `protected`, la del lector y los archivos de su agente; rutas relativas a la raíz del paquete.
     * Sin $protected (en el proyecto, que lo ignora), no se escribe. `served`, los prefijos que sirve el proyecto, solo si
     * hay alguno: lo escribe el proyecto y viaja igual por la exportación, la importación y «Actualizar el paquete».
     *
     * @param string $site
     * @param array<string,string> $siteHashes Ruta relativa a site/ => sha256
     * @param array<string,string>|null $protected Ruta relativa a la raíz del paquete => sha256
     * @param string[] $served PublicSite::servedPrefixes()
     * @return string
     */
    public static function manifest(string $site, array $siteHashes, ?array $protected = null, array $served = []): string
    {
        $files = [];
        foreach ($siteHashes as $path => $hash) {
            if (preg_match(self::HIDDEN_PATTERN, (string) $path) !== 1) {
                $files[self::SITE_DIRECTORY . '/' . $path] = $hash;
            }
        }
        ksort($files, \SORT_STRING);
        $manifest = ['name' => $site, 'formatVersion' => MarkRules::formatVersion(), 'files' => $files === [] ? new \stdClass() : $files];
        if ($protected !== null) {
            ksort($protected, \SORT_STRING);
            $manifest['protected'] = $protected === [] ? new \stdClass() : $protected;
        }
        if ($served !== []) {
            $manifest['served'] = array_values($served);
        }
        return json_encode($manifest, \JSON_PRETTY_PRINT | self::JSON_FLAGS) . "\n";
    }
}
