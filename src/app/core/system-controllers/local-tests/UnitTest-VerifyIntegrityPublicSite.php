<?php

//Las comprobaciones 89 y 90 de verify-integrity: PROJECT.md más viejo que la integración y los archivos del proyecto. Solo
//avisan. Cada caso, sobre una raíz temporal propia con su repositorio de juguete: el repositorio real no se toca.
//@areas nucleo

use PiecesPHP\PublicSite\Repository;
use PiecesPHP\PublicSite\SiteContract;
use PiecesPHP\PublicSite\SiteImporter;
use PiecesPHP\PublicSite\SiteProjectFiles;
use PiecesPHP\Terminal\CliActions;
use Terminal\Distribution;
use Terminal\Tasks\VerifyIntegrityTask;
use Terminal\TestRun;

CliActions::make('unit-tests:core/verify-integrity-public-site', function ($args) {

    echoTerminal("\e[33m[TEST:verify-integrity-public-site] 89 y 90: avisan de un PROJECT.md viejo y de los archivos del proyecto, y nunca fallan\e[39m");
    echoTerminal('');

    TestRun::dropGitEnvironment();
    $passed = 0;
    $failed = 0;
    $check = function (bool $condition, string $name, mixed $detail = '') use (&$passed, &$failed): void {
        if ($condition) {
            $passed++;
            echoTerminal("   \e[32m[PASÓ]\e[39m {$name}");
        } else {
            $failed++;
            $text = is_string($detail) ? $detail : (string) json_encode($detail, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
            echoTerminal("   \e[31m[FALLÓ]\e[39m {$name}" . ($text !== '' ? ' — ' . mb_substr($text, 0, 1500) : ''));
        }
    };

    $root = rtrim((string) realpath(sys_get_temp_dir()), '/') . '/zz-vi-public-site-' . getmypid() . '-' . bin2hex(random_bytes(3));
    $repo = "{$root}/repo";
    $project = "{$repo}/files/design/PROJECT.md";
    $integration = "{$repo}/src/integration";
    $adapted = "{$repo}/files/design/adaptado/pcs.json";
    $imported = "{$repo}/src/app/view/zz-sitio/pcs.json";
    $manifest = '{"name":"zz-sitio"}' . "\n";
    $write = fn (string $file, string $content) => SiteImporter::write($file, $content);
    $commit = function (string $message) use ($repo): void {
        TestRun::assertToyRepository($repo);
        $identity = ['-c', 'user.name=zz', '-c', 'user.email=zz@zz.invalid', '-c', 'commit.gpgsign=false', '-c', 'core.hooksPath=/dev/null'];
        if (Repository::run($repo, ['add', '-A']) === null || Repository::run($repo, [...$identity, 'commit', '-q', '-m', $message]) === null) {
            throw new \RuntimeException("git falló en el repositorio de juguete: {$message}");
        }
    };
    $remove = function (string ...$files): void {
        foreach ($files as $file) {
            if (is_file($file) && !unlink($file)) {
                throw new \RuntimeException("no se pudo borrar {$file}");
            }
        }
    };
    /** @return array{info:string[],notices:string[]} */
    $look = fn (?bool $processes = null): array => (new \ReflectionMethod(VerifyIntegrityTask::class, 'publicSiteDesignNotices'))->invoke(null, $repo, $processes);
    //De un resultado, las líneas de una comprobación.
    $of = fn (array $lines, string $number): array => array_values(array_filter($lines, fn (string $line): bool => str_starts_with($line, "{$number} ")));
    $silent = fn (array $result, string $why): bool => $result['notices'] === [] && count($result['info']) === 1 && str_starts_with($result['info'][0], '89 y 90 ') && str_contains($result['info'][0], 'nada que mirar') && str_contains($result['info'][0], $why);
    $previousContract = [SiteContract::swapForTesting(null), SiteContract::swapFilesForTesting(null), SiteContract::swapHandledForTesting(null)];

    try {
        $write("{$repo}/README.md", "zz\n");

        echoTerminal('[n] Nada que mirar: una línea que lo dice, y ningún aviso');
        $write($project, "# Reglas\n");
        $check($silent($look(), 'repositorio del framework'), 'n1 en el repositorio del framework, aunque tenga files/design/', $look());
        $write("{$repo}/" . Distribution::MARK_FILE, "etiqueta: v0\n");
        $check($silent($look(), 'git'), 'n2 sin repositorio de git', $look());
        TestRun::createToyRepository($repo);
        $check($silent($look(), 'algún commit'), 'n3 con un repositorio sin commits', $look());
        $check($silent($look(false), 'proc_open()'), 'n4 si este PHP no puede lanzar git', $look(false));
        $remove($project);
        $left = SiteImporter::removeTree("{$repo}/files");
        $commit('partida');
        $check($left === 0 && $silent($look(), 'no tiene files/design/'), 'n5 en un proyecto sin files/design/', $look());

        echoTerminal('[p] 89: PROJECT.md más viejo que la integración');
        $write("{$integration}/contract.js", "//uno\n");
        $write("{$integration}/footer.html", "<footer>uno</footer>\n");
        $write("{$integration}/ProjectContract.php", "<?php\n\nuse PiecesPHP\\PublicSite\\SiteContract;\n\nSiteContract::requireFile('assets/js/contract.js', 'Falta.', __DIR__ . '/contract.js');\nSiteContract::starterFile('parts/footer.html', __DIR__ . '/footer.html');\n");
        require "{$integration}/ProjectContract.php";
        $write("{$repo}/files/design/nota.md", "zz\n");
        $commit('la integración');
        $none = $look();
        $check($none['notices'] === [] && str_contains(implode(' ', $of($none['info'], '89')), 'no existe files/design/PROJECT.md'), 'p1 sin PROJECT.md, nada que mirar', $none);
        $write($project, "# Reglas\n");
        $writing = $look();
        $check($writing['notices'] === [] && str_contains(implode(' ', $of($writing['info'], '89')), 'sin commitear'), 'p2 con PROJECT.md sin commitear, nada que mirar', $writing);
        $commit('PROJECT.md');
        $current = $look();
        $check($current['notices'] === [] && str_contains(implode(' ', $of($current['info'], '89')), 'al día. Mirados, 2 archivo(s) que el proyecto entrega y 1 que declaran'), 'p3 al día: lo dice, con cuántos miró', $current);
        $write("{$integration}/ProjectContract.php", (string) file_get_contents("{$integration}/ProjectContract.php") . "//otra cosa\n");
        $commit('el código que declara');
        $declaring = $of($look()['notices'], '89');
        $check(count($declaring) === 1 && str_contains($declaring[0], 'src/integration/ProjectContract.php') && str_contains($declaring[0], 'por otra cosa') && !str_contains($declaring[0], 'se parará'), 'p4 DISCRIMINANTE: cambió el código que declara el contrato: un aviso, que no anuncia una parada', $declaring);
        $write("{$integration}/contract.js", "//dos\n");
        $commit('lo que se entrega');
        $both = $of($look()['notices'], '89');
        $check(count($both) === 2 && str_contains($both[0], 'src/integration/contract.js') && !str_contains($both[0], 'footer.html') && str_contains($both[0], 'se parará') && str_contains($both[0], 'force=yes') && str_contains($both[1], 'ProjectContract.php'), 'p5 DISCRIMINANTE: cambió lo que el proyecto entrega: otro aviso, con el archivo y qué hacer', $both);
        $write($project, "# Reglas dos\n");
        $commit('PROJECT.md al día');
        $check($look()['notices'] === [], 'p6 con PROJECT.md commiteado después, los dos se van', $look());

        echoTerminal('[f] 90: los archivos del proyecto');
        $early = $look();
        $check($early['notices'] === [] && str_contains(implode(' ', $of($early['info'], '90')), 'todavía no hay un diseño'), 'f1 sin un diseño adaptado ni importado, que falten no es un aviso', $early);
        $write($imported, $manifest);
        $inactive = $of($look()['notices'], '90');
        $check(count($inactive) === 1 && str_contains($inactive[0], 'public-site-project-files site=<nombre>'), 'f2 importado sin activar: avisa, y la orden pide el sitio, que no se puede deducir', $inactive);
        $remove($imported);
        $write($adapted, $manifest);
        $missing = $of($look()['notices'], '90');
        $files = [SiteProjectFiles::COMPILE_SCRIPT, SiteProjectFiles::PACKAGE_SCRIPT, SiteProjectFiles::GUIDE_FILE];
        $check(count($missing) === 1 && str_contains($missing[0], 'faltan: ' . implode(', ', $files) . '. ') && str_contains($missing[0], 'public-site-project-files y commitéalos'), 'f3 DISCRIMINANTE: con el diseño adaptado y sin ellos, un aviso con los tres y la orden', $missing);
        $written = SiteProjectFiles::write($repo, 'zz-sitio');
        $ok = $look();
        $check($written['ok'] && $ok['notices'] === [] && str_contains(implode(' ', $of($ok['info'], '90')), 'al día, ' . implode(', ', $files)), 'f4 escritos, al día', [$written, $ok]);
        $write($adapted, '{"name":"zz-otro"}' . "\n");
        $outdated = $of($look()['notices'], '90');
        $check(count($outdated) === 1 && str_contains($outdated[0], 'quedaron viejos: ') && str_contains($outdated[0], SiteProjectFiles::PACKAGE_SCRIPT) && str_contains($outdated[0], 'Rehazlos con'), 'f5 DISCRIMINANTE: viejos: un aviso con la orden que los rehace', $outdated);
        $write($adapted, $manifest);
        $write("{$repo}/" . SiteProjectFiles::COMPILE_SCRIPT, (string) file_get_contents("{$repo}/" . SiteProjectFiles::COMPILE_SCRIPT) . "echo zz\n");
        $remove("{$repo}/" . SiteProjectFiles::GUIDE_FILE);
        $edited = $of($look()['notices'], '90');
        $check(count($edited) === 2 && str_contains($edited[0], 'faltan: ' . SiteProjectFiles::GUIDE_FILE . '. ') && str_contains($edited[1], 'cambiados a mano: ' . SiteProjectFiles::COMPILE_SCRIPT . '. ') && str_contains($edited[1], 'no los pisa'), 'f6 DISCRIMINANTE: uno cambiado a mano y otro que falta: un aviso por cada grupo', $edited);

        echoTerminal('[e] Nunca es un fallo');
        $contract = SiteContract::swapFilesForTesting(null);
        /** @phpstan-ignore argument.type */
        SiteContract::swapFilesForTesting(['project' => ['zz.js' => []], 'starter' => []]);
        try {
            $broken = $look();
        } finally {
            SiteContract::swapFilesForTesting($contract);
        }
        $check(count($of($broken['notices'], '89')) === 1 && str_contains($of($broken['notices'], '89')[0], 'no se pudo mirar. TypeError: ') && count($of($broken['notices'], '90')) === 2, 'e1 DISCRIMINANTE: una excepción en la 89 sale como aviso, y la 90 corre igual', $broken);
        $report = new \ReflectionMethod(VerifyIntegrityTask::class, 'reportPublicSiteDesign');
        //La terminal no se puede capturar aquí: lo que se mira es que no devuelva nada que main() pueda sumar.
        $check((string) $report->getReturnType() === 'void' && $report->invoke(null, $repo) === null, 'e2 la tarea imprime los avisos (arriba) y no devuelve nada que contar como fallo');
        $main = new \ReflectionMethod(VerifyIntegrityTask::class, 'main');
        $source = implode('', array_slice((array) file((string) $main->getFileName()), $main->getStartLine() - 1, $main->getEndLine() - $main->getStartLine() + 1));
        $check(preg_match('/^\s*self::reportPublicSiteDesign\(\);\s*$/m', $source) === 1, 'e3 y verify-integrity la corre');
        $check(array_intersect([89, 90], array_keys(VerifyIntegrityTask::DISTRIBUTION_REQUIREMENTS)) === [], 'e4 corren también en la distribución: no necesitan nada que no viaje');
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        SiteContract::swapForTesting($previousContract[0]);
        SiteContract::swapFilesForTesting($previousContract[1]);
        SiteContract::swapHandledForTesting($previousContract[2]);
        $left = SiteImporter::removeTree($root);
        $check($left === 0 && !is_dir($root), 'z1 el temporal se borró', "{$left} sin borrar");
    }

    $total = $passed + $failed;
    echoTerminal(' ');
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('verify-integrity, 89 y 90: avisa de un PROJECT.md más viejo que la integración y de los archivos del proyecto que faltan, quedaron viejos o se cambiaron a mano; dice cuándo no hay nada que mirar, y nunca suma un fallo.')->setEffects([CliActions::EFFECT_FILES])->register();
