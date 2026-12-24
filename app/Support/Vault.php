<?php

namespace App\Support;

use Generator;
use RuntimeException;

/** Files that only this installation can read: packed, and sealed piece by piece with a key made from the key of the app. */
class Vault
{
    private const PIECE = 1 << 20;

    private const MARK = "SALONBK1\n";

    private static function key(): string
    {
        $key = (string) config('app.key');
        $key = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7)) : $key;

        return hash_hkdf('sha256', $key, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES, 'salon-backup');
    }

    /** @param iterable<string> $lines */
    public static function write(string $path, iterable $lines): void
    {
        $out = fopen("$path.part", 'wb') ?: throw new RuntimeException("$path cannot be written.");
        [$state, $head] = sodium_crypto_secretstream_xchacha20poly1305_init_push(self::key());
        fwrite($out, self::MARK.$head);
        $zip = deflate_init(ZLIB_ENCODING_GZIP);
        $kept = '';
        $seal = function (string $piece, bool $last) use (&$state, $out): void {
            $sealed = sodium_crypto_secretstream_xchacha20poly1305_push($state, $piece, '', $last ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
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
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull(fread($in, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES), self::key());
        $zip = inflate_init(ZLIB_ENCODING_GZIP);
        [$kept, $tag] = ['', null];
        while (($size = fread($in, 4)) !== false && strlen($size) === 4) {
            $piece = sodium_crypto_secretstream_xchacha20poly1305_pull($state, stream_get_contents($in, unpack('N', $size)[1]));
            $piece === false && throw new RuntimeException('The backup is damaged, or was made with another APP_KEY.');
            [$text, $tag] = $piece;
            $kept .= inflate_add($zip, $text);
            $lines = explode("\n", $kept);
            $kept = array_pop($lines);
            yield from $lines;
        }
        $tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL ?: throw new RuntimeException('The backup is cut off.');
        fclose($in);
    }
}
