<?php

namespace R2Soft\Utils\Tests;

use PHPUnit\Framework\TestCase;

/** Chamada esquecida não pode mostrar dados fora do desenvolvimento. */
class DebugBloqueadoTest extends TestCase
{
    /** Roda em outro processo, porque a função encerra a execução. */
    private function rodar(string $funcao, array $ambiente, bool $stop): array
    {
        $raiz = dirname(__DIR__);
        $codigo = '<?php require ' . var_export($raiz . '/vendor/autoload.php', true) . ';'
            . 'putenv("APP_ENV"); unset($_ENV["APP_ENV"], $_SERVER["APP_ENV"]);';
        foreach ($ambiente as $fonte => $valor) {
            $codigo .= $fonte === 'getenv' ? "putenv('APP_ENV=$valor');" : "\${$fonte}['APP_ENV'] = '$valor';";
        }
        $codigo .= '$_SERVER["DB_PASSWORD"] = "segredo-server"; $_SESSION = ["t" => "segredo-sessao"];'
            . '$_COOKIE = ["c" => "segredo-cookie"]; $_POST = ["p" => "segredo-post"];'
            . $funcao . '("valor-da-variavel", ' . var_export($stop, true) . '); echo "CONTINUOU";';

        $arquivo = tempnam(sys_get_temp_dir(), 'dbg');
        file_put_contents($arquivo, $codigo);
        $log = $arquivo . '.log';
        exec(escapeshellarg(PHP_BINARY) . ' -d log_errors=1 -d error_log=' . escapeshellarg($log) . ' '
            . escapeshellarg($arquivo) . ' 2>&1', $saida);
        $registro = is_file($log) ? file_get_contents($log) : '';
        @unlink($arquivo);
        @unlink($log);

        return [implode("\n", $saida), $registro, $arquivo];
    }

    /** @dataProvider bloqueados */
    public function testNaoMostraNadaForaDoDesenvolvimento(string $funcao, array $ambiente): void
    {
        foreach ([true, false] as $stop) {
            [$saida, $log, $arquivo] = $this->rodar($funcao, $ambiente, $stop);
            $this->assertSame($stop ? '' : 'CONTINUOU', $saida);
            $this->assertStringContainsString('debug esquecido no código: ' . $arquivo . ':1', $log);
            $this->assertStringNotContainsString('valor-da-variavel', $log);
            $this->assertStringNotContainsString('segredo', $log);
        }
    }

    public static function bloqueados(): array
    {
        $casos = [];
        foreach (['debug', 'debug_pre', 'ddd'] as $funcao) {
            $casos["$funcao produção"] = [$funcao, ['getenv' => 'production']];
            $casos["$funcao homologação"] = [$funcao, ['_ENV' => 'dev']];
            $casos["$funcao sem APP_ENV"] = [$funcao, []];
            $casos["$funcao fontes divergentes"] = [$funcao, ['getenv' => 'local', '_SERVER' => 'production']];
        }

        return $casos;
    }

    /** @dataProvider liberados */
    public function testNoDesenvolvimentoMostraSoAVariavel(string $funcao, string $ambiente): void
    {
        [$saida, $log] = $this->rodar($funcao, ['getenv' => $ambiente], true);
        $this->assertStringContainsString('valor-da-variavel', $saida);
        $this->assertStringNotContainsString('segredo', $saida);
        $this->assertStringNotContainsString('debug esquecido', $log);
    }

    public static function liberados(): array
    {
        $casos = [];
        foreach (['debug', 'debug_pre', 'ddd'] as $funcao) {
            foreach (['local', 'debug', 'development', 'testing'] as $ambiente) {
                $casos["$funcao $ambiente"] = [$funcao, $ambiente];
            }
        }

        return $casos;
    }

    public function testPainelNaoLeSessaoCookiesNemPost(): void
    {
        $fonte = file_get_contents(dirname(__DIR__) . '/src/Utils.php');
        foreach (['$_SESSION', '$_COOKIE', '$_POST', '$_SERVER ??'] as $trecho) {
            $this->assertStringNotContainsString($trecho, str_replace('Sessão, cookies, POST e $_SERVER trazem', '', $fonte));
        }
    }
}
