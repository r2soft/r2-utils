<?php
declare(strict_types=1);

namespace R2Soft\Utils\Tests;

use PHPUnit\Framework\TestCase;
use R2Soft\Utils\Credenciais;
use RuntimeException;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;

final class CredenciaisTest extends TestCase
{
    private const SEGREDO = 'segredo-de-teste-ção-123';

    protected function tearDown(): void
    {
        putenv(Credenciais::VARIAVEL);
        unset($_ENV[Credenciais::VARIAVEL], $_SERVER[Credenciais::VARIAVEL]);
    }

    public function testCifraEDecifra(): void
    {
        $c = new Credenciais(Credenciais::gerarChave());

        foreach ([self::SEGREDO, '0', ' com espaços ', "-----BEGIN KEY-----\n" . str_repeat("abc\n", 2000)] as $texto) {
            $cifrado = $c->cifrar($texto);
            self::assertStringStartsWith('enc:v1:', $cifrado);
            self::assertTrue(Credenciais::estaCifrado($cifrado));
            self::assertSame($texto, $c->decifrar($cifrado));
        }
    }

    public function testMesmoTextoGeraValoresDiferentes(): void
    {
        $c = new Credenciais(Credenciais::gerarChave());

        self::assertNotSame($c->cifrar(self::SEGREDO), $c->cifrar(self::SEGREDO));
        self::assertStringNotContainsString(self::SEGREDO, $c->cifrar(self::SEGREDO));
    }

    public function testVazioENuloNaoMudam(): void
    {
        $c = new Credenciais(Credenciais::gerarChave());

        self::assertNull($c->cifrar(null));
        self::assertSame('', $c->cifrar(''));
        self::assertNull($c->decifrar(null));
        self::assertSame('', $c->decifrar(''));
    }

    public function testTextoPuroELidoMesmoSemChave(): void
    {
        self::assertSame(self::SEGREDO, (new Credenciais(null))->decifrar(self::SEGREDO));
        self::assertSame(self::SEGREDO, Credenciais::doAmbiente()->decifrar(self::SEGREDO));
    }

    public function testCifrarDeNovoNaoCifraDuasVezes(): void
    {
        $c = new Credenciais(Credenciais::gerarChave());
        $cifrado = $c->cifrar(self::SEGREDO);

        self::assertSame($cifrado, $c->cifrar($cifrado));
    }

    public function testCifrarValorDeOutraChaveFalha(): void
    {
        $cifrado = (new Credenciais(Credenciais::gerarChave()))->cifrar(self::SEGREDO);

        $this->expectException(RuntimeException::class);
        (new Credenciais(Credenciais::gerarChave()))->cifrar($cifrado);
    }

    public function testSemChaveNaoGravaTextoPuro(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(Credenciais::VARIAVEL);
        (new Credenciais(null))->cifrar(self::SEGREDO);
    }

    public function testSemChaveNaoDevolveOValorCifrado(): void
    {
        $cifrado = (new Credenciais(Credenciais::gerarChave()))->cifrar(self::SEGREDO);

        $this->expectException(RuntimeException::class);
        (new Credenciais(null))->decifrar($cifrado);
    }

    public function testQualquerByteAlteradoFalha(): void
    {
        $c = new Credenciais(Credenciais::gerarChave());
        $bytes = base64_decode(substr($c->cifrar('abc'), strlen('enc:v1:')), true);

        for ($i = 0; $i < strlen($bytes); $i++) {
            $alterado = $bytes;
            $alterado[$i] = chr(ord($alterado[$i]) ^ 1);
            try {
                $c->decifrar('enc:v1:' . base64_encode($alterado));
                self::fail("byte $i alterado foi aceito");
            } catch (RuntimeException $e) {
                self::assertStringNotContainsString('abc', $e->getMessage());
            }
        }
    }

    /** @dataProvider valoresInvalidos */
    public function testValorCifradoInvalidoFalha(string $valor): void
    {
        $this->expectException(RuntimeException::class);
        (new Credenciais(Credenciais::gerarChave()))->decifrar($valor);
    }

    public static function valoresInvalidos(): array
    {
        return [
            'so o prefixo' => ['enc:v1:'],
            'base64 invalido' => ['enc:v1:***'],
            'curto demais' => ['enc:v1:' . base64_encode(str_repeat('a', 28))],
            'versao desconhecida' => ['enc:v2:' . base64_encode(str_repeat('a', 60))],
        ];
    }

    /** @dataProvider chavesInvalidas */
    public function testChaveInvalidaFalhaSemMostrarAChave(string $chave): void
    {
        try {
            new Credenciais($chave);
            self::fail('chave invalida foi aceita');
        } catch (RuntimeException $e) {
            self::assertStringNotContainsString($chave, $e->getMessage());
        }
    }

    public static function chavesInvalidas(): array
    {
        return [
            'nao e base64' => ['chave-*-invalida'],
            '16 bytes' => [base64_encode(str_repeat('k', 16))],
            '33 bytes' => [base64_encode(str_repeat('k', 33))],
        ];
    }

    public function testLeAChaveDeQualquerOrigemDoAmbiente(): void
    {
        $chave = Credenciais::gerarChave();
        $cifrado = (new Credenciais($chave))->cifrar(self::SEGREDO);

        $_ENV[Credenciais::VARIAVEL] = $chave;
        self::assertSame(self::SEGREDO, Credenciais::doAmbiente()->decifrar($cifrado));
        unset($_ENV[Credenciais::VARIAVEL]);

        $_SERVER[Credenciais::VARIAVEL] = $chave;
        self::assertSame(self::SEGREDO, Credenciais::doAmbiente()->decifrar($cifrado));
        unset($_SERVER[Credenciais::VARIAVEL]);

        putenv(Credenciais::VARIAVEL . '=' . $chave);
        self::assertSame(self::SEGREDO, Credenciais::doAmbiente()->decifrar($cifrado));
    }

    public function testDumpNaoMostraAChave(): void
    {
        $chave = str_repeat('K', 32);
        $c = new Credenciais(base64_encode($chave));

        ob_start();
        var_dump($c);
        $dump = ob_get_clean() . print_r($c, true) . var_export($c, true) . json_encode($c);
        // usado pelo debug() deste pacote; mostra propriedades privadas
        $dump .= (new CliDumper())->dump((new VarCloner())->cloneVar($c), true);

        self::assertStringContainsString('Credenciais', $dump);
        self::assertStringNotContainsString($chave, $dump);
        self::assertStringNotContainsString(base64_encode($chave), $dump);
    }

    public function testNaoPodeSerSerializada(): void
    {
        $this->expectException(RuntimeException::class);
        serialize(new Credenciais(Credenciais::gerarChave()));
    }

    /** Valor montado à mão: se falhar, o formato mudou e os dados já gravados deixariam de abrir. */
    public function testFormatoV1NaoMuda(): void
    {
        $chave = base64_encode(str_repeat("\x01", 32));
        $iv = str_repeat("\x02", 12);
        $tag = '';
        $texto = openssl_encrypt('formato', 'aes-256-gcm', str_repeat("\x01", 32), OPENSSL_RAW_DATA, $iv, $tag);

        self::assertSame('formato', (new Credenciais($chave))->decifrar('enc:v1:' . base64_encode($iv . $tag . $texto)));
    }
}
