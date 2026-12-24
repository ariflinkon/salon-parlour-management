<?php

namespace Tests\Feature;

use App\Support\Vault;
use RuntimeException;
use Tests\TestCase;

class VaultTest extends TestCase
{
    /** Random lines do not pack well, so the file has several pieces. */
    public function test_a_long_file_comes_back_and_no_piece_can_be_cut_or_moved(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'vault');
        $lines = array_map(fn (): string => bin2hex(random_bytes(500)), range(1, 5000));
        try {
            Vault::write($path, $lines);
            $this->assertSame($lines, iterator_to_array(Vault::read($path), false));

            $whole = file_get_contents($path);
            [$head, $rest, $pieces] = [substr($whole, 0, 41), substr($whole, 41), []];
            while ($rest !== '') {
                $size = 4 + unpack('N', $rest)[1];
                $pieces[] = substr($rest, 0, $size);
                $rest = substr($rest, $size);
            }
            $this->assertGreaterThan(2, count($pieces));
            $this->refused($path, $head.implode('', array_slice($pieces, 0, -1)), 'cut off');
            $this->refused($path, $head.$pieces[1].$pieces[0].implode('', array_slice($pieces, 2)), 'damaged');
            $this->refused($path, $whole.$pieces[0], 'damaged');
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
            $this->refused($path, $whole, 'another APP_KEY');
        } finally {
            unlink($path);
        }
    }

    private function refused(string $path, string $content, string $why): void
    {
        file_put_contents($path, $content);
        try {
            iterator_to_array(Vault::read($path), false);
            $this->fail("read although it is $why");
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($why, $e->getMessage());
        }
    }
}
