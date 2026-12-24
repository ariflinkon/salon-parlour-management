<?php

namespace App\Support;

use Generator;
use RuntimeException;

/**
 * Files that only this installation can read: packed, and sealed piece by piece with AES-256-GCM. Every file has a key of its own,
 * made from the key of the app. The number of a piece and whether it is the last are part of its seal, so none can be left out or moved.
 * OpenSSL and not sodium, because shared hosting often has PHP without sodium.
 */
class Vault
{
    private const PIECE = 1 << 20;

    private const MARK = "SALONBK2\n";

    private const SALT = 32;

    private const TAG = 16;

    private static function key(string $salt): string
    {
        $key = (string) config('app.key');
        $key = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7)) : $key;

        return hash_hkdf('sha256', $key, 32, 'salon-backup', $salt);
    }

    private static function nonce(int $number, bool $last): string
    {
        return pack('JN', $number, (int) $last);
    }

    /** @param iterable<string> $lines */
    public static function write(string $path, iterable $lines): void
    {
        $out = fopen("$path.part", 'wb') ?: throw new RuntimeException("$path cannot be written.");
        $salt = random_bytes(self::SALT);
        fwrite($out, self::MARK.$salt);
        [$key, $number] = [self::key($salt), 0];
        $zip = deflate_init(ZLIB_ENCODING_GZIP);
        $kept = '';
        $seal = function (string $piece, bool $last) use ($key, &$number, $out): void {
            $sealed = openssl_encrypt($piece, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, self::nonce($number++, $last), $tag, '', self::TAG);
            $sealed = $sealed === false ? throw new RuntimeException('The backup could not be sealed.') : $tag.$sealed;
            // A full disk must not look like a good backup.
            fwrite($out, pack('N', strlen($sealed)).$sealed) === strlen($sealed) + 4 ?: throw new RuntimeException('The backup could not be written. Is the disk full?');
        };
        foreach ($lines as $line) {
            $kept .= deflate_add($zip, "$line\n", ZLIB_NO_FLUSH);
            while (strlen($kept) >= self::PIECE) {
                $seal(substr($kept, 0, self::PIECE), false);
                $kept = substr($kept, self::PIECE);
            }
        }
        $seal($kept.deflate_add($zip, '', ZLIB_FINISH), true);
        fclose($out);
        rename("$path.part", $path);
    }

    /** @return Generator<int, string> */
    public static function read(string $path): Generator
    {
        $in = fopen($path, 'rb') ?: throw new RuntimeException("$path cannot be read.");
        if (fread($in, strlen(self::MARK)) !== self::MARK) {
            throw new RuntimeException('This is not a backup of this product.');
        }
        $key = self::key((string) fread($in, self::SALT));
        $zip = inflate_init(ZLIB_ENCODING_GZIP);
        [$kept, $number, $last] = ['', 0, false];
        while (($size = fread($in, 4)) !== false && strlen($size) === 4) {
            $piece = (string) stream_get_contents($in, unpack('N', $size)[1]);
            $open = fn (bool $last): string|false => openssl_decrypt(substr($piece, self::TAG), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, self::nonce($number, $last), substr($piece, 0, self::TAG));
            $text = $last || strlen($piece) < self::TAG ? false : $open(false);
            if ($text === false && ! $last && strlen($piece) >= self::TAG) {
                $last = ($text = $open(true)) !== false;
            }
            $text === false && throw new RuntimeException('The backup is damaged, or was made with another APP_KEY.');
            $number++;
            $kept .= inflate_add($zip, $text);
            $lines = explode("\n", $kept);
            $kept = array_pop($lines);
            yield from $lines;
        }
        $last ?: throw new RuntimeException('The backup is cut off.');
        fclose($in);
    }
}
