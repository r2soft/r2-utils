<?php
declare(strict_types=1);

namespace R2Soft\Utils;

use RuntimeException;
use WeakMap;

/**
 * Cifra e decifra credenciais guardadas no banco (AES-256-GCM).
 *
 * Formato gravado: enc:v1:<base64(iv de 12 bytes + tag de 16 bytes + texto cifrado)>
 *
 * - Valor sem o prefixo é texto puro e volta igual, mesmo sem chave: permite ler os dois formatos na conversão.
 * - Valor com o prefixo só volta decifrado; sem a chave certa, ou se foi alterado, lança RuntimeException.
 * - Sem chave, cifrar() lança RuntimeException; nunca devolve o texto puro para gravar.
 *
 * A chave são 32 bytes em base64 na variável de ambiente CREDENCIAIS_KEY. Para gerar:
 *   php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'
 */
final class Credenciais
{
    public const VARIAVEL = 'CREDENCIAIS_KEY';

    private const PREFIXO = 'enc:v1:';
    private const CIFRA = 'aes-256-gcm';
    private const TAMANHO_CHAVE = 32;
    private const TAMANHO_IV = 12;
    private const TAMANHO_TAG = 16;

    /**
     * Chave de cada instância. Fica fora das propriedades do objeto porque debug() e dump() mostram as privadas.
     *
     * @var WeakMap<self, string>|null
     */
    private static ?WeakMap $chaves = null;

    public function __construct(#[\SensitiveParameter] ?string $chaveBase64)
    {
        if ($chaveBase64 === null || $chaveBase64 === '') {
            return;
        }

        $chave = base64_decode($chaveBase64, true);
        if ($chave === false || strlen($chave) !== self::TAMANHO_CHAVE) {
            throw new RuntimeException(self::VARIAVEL . ' inválida: esperados 32 bytes em base64.');
        }
        self::$chaves ??= new WeakMap();
        self::$chaves[$this] = $chave;
    }

    public static function doAmbiente(): self
    {
        $chave = $_ENV[self::VARIAVEL] ?? $_SERVER[self::VARIAVEL] ?? getenv(self::VARIAVEL);

        return new self(is_string($chave) ? trim($chave) : null);
    }

    public static function gerarChave(): string
    {
        return base64_encode(random_bytes(self::TAMANHO_CHAVE));
    }

    public static function estaCifrado(#[\SensitiveParameter] ?string $valor): bool
    {
        return $valor !== null && preg_match('/^enc:v\d+:/', $valor) === 1;
    }

    /** Nulo e vazio não mudam. Valor já cifrado volta igual, desde que abra com a chave atual. */
    public function cifrar(#[\SensitiveParameter] ?string $texto): ?string
    {
        if ($texto === null || $texto === '') {
            return $texto;
        }
        if (self::estaCifrado($texto)) {
            $this->decifrar($texto);
            return $texto;
        }

        $iv = random_bytes(self::TAMANHO_IV);
        $tag = '';
        $cifrado = openssl_encrypt($texto, self::CIFRA, $this->chave(), OPENSSL_RAW_DATA, $iv, $tag, '', self::TAMANHO_TAG);
        if ($cifrado === false) {
            throw new RuntimeException('Falha ao cifrar a credencial.');
        }

        return self::PREFIXO . base64_encode($iv . $tag . $cifrado);
    }

    /** Texto puro, nulo e vazio voltam iguais. */
    public function decifrar(#[\SensitiveParameter] ?string $valor): ?string
    {
        if (!self::estaCifrado($valor)) {
            return $valor;
        }
        if (strpos($valor, self::PREFIXO) !== 0) {
            throw new RuntimeException('Credencial cifrada em versão desconhecida.');
        }

        $bytes = base64_decode(substr($valor, strlen(self::PREFIXO)), true);
        if ($bytes === false || strlen($bytes) <= self::TAMANHO_IV + self::TAMANHO_TAG) {
            throw new RuntimeException('Credencial cifrada em formato inválido.');
        }

        $texto = openssl_decrypt(
            substr($bytes, self::TAMANHO_IV + self::TAMANHO_TAG),
            self::CIFRA,
            $this->chave(),
            OPENSSL_RAW_DATA,
            substr($bytes, 0, self::TAMANHO_IV),
            substr($bytes, self::TAMANHO_IV, self::TAMANHO_TAG)
        );
        if ($texto === false) {
            throw new RuntimeException('Credencial não pôde ser decifrada: chave errada ou valor alterado.');
        }

        return $texto;
    }

    public function __serialize(): array
    {
        throw new RuntimeException('Credenciais não pode ser serializada.');
    }

    private function __clone()
    {
    }

    private function chave(): string
    {
        return self::$chaves[$this]
            ?? throw new RuntimeException(self::VARIAVEL . ' não configurada neste servidor.');
    }
}
