<?php

namespace Phord\Laravel\Octane;

use Illuminate\Http\UploadedFile;

/**
 * Pure-userland multipart/form-data parser.
 *
 * Normally PHP's SAPI parses multipart bodies into $_POST/$_FILES, but in worker
 * mode the body arrives as a raw frame and the framework never parses it. This
 * reconstructs the fields and file uploads so $request->input() / $request->file()
 * work. Parsing is byte-safe (substr/explode, not regex over the body) so binary
 * file contents survive intact.
 *
 * Temp files created for uploads are tracked and removed by cleanup() after each
 * request (there's no SAPI to clean them up for us).
 *
 * Laravel-specific: it constructs Illuminate UploadedFile instances, so it lives
 * in phord/laravel rather than core.
 */
class MultipartParser
{
    /** @var string[] temp file paths created for the current request */
    private static array $tempFiles = [];

    /**
     * Extract the boundary token from a multipart Content-Type header.
     */
    public static function boundary(string $contentType): ?string
    {
        if (preg_match('/boundary=(?:"([^"]+)"|([^;,\s]+))/i', $contentType, $m)) {
            return $m[1] !== '' ? $m[1] : $m[2];
        }

        return null;
    }

    /**
     * Parse a multipart body into [fields, files], where files are
     * Illuminate UploadedFile instances (constructed in "test" mode so they can
     * be moved/stored without a real SAPI upload).
     *
     * @return array{0: array, 1: array}
     */
    public static function parse(string $body, string $boundary): array
    {
        $fields = [];
        $files = [];

        foreach (explode('--' . $boundary, $body) as $segment) {
            // Skip the preamble (empty) and the closing "--" delimiter.
            $segment = ltrim($segment, "\r\n");
            if ($segment === '' || str_starts_with($segment, '--')) {
                continue;
            }

            $sep = strpos($segment, "\r\n\r\n");
            if ($sep === false) {
                continue;
            }

            $headers = self::parseHeaders(substr($segment, 0, $sep));
            $partBody = substr($segment, $sep + 4);

            // The part body is terminated by the CRLF that precedes the next
            // boundary — strip exactly that one (byte-safe).
            if (str_ends_with($partBody, "\r\n")) {
                $partBody = substr($partBody, 0, -2);
            }

            $disposition = $headers['content-disposition'] ?? '';
            if (! preg_match('/name="([^"]*)"/', $disposition, $nameMatch)) {
                continue;
            }
            $name = $nameMatch[1];

            if (preg_match('/filename="([^"]*)"/', $disposition, $fileMatch)) {
                $tmp = tempnam(sys_get_temp_dir(), 'phord-up-');
                file_put_contents($tmp, $partBody);
                self::$tempFiles[] = $tmp;

                $upload = new UploadedFile(
                    $tmp,
                    $fileMatch[1],
                    $headers['content-type'] ?? 'application/octet-stream',
                    UPLOAD_ERR_OK,
                    true, // test mode: not a real SAPI upload
                );

                self::assign($files, $name, $upload);
            } else {
                self::assign($fields, $name, $partBody);
            }
        }

        return [$fields, $files];
    }

    /**
     * Remove temp files created while parsing the current request.
     */
    public static function cleanup(): void
    {
        foreach (self::$tempFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        self::$tempFiles = [];
    }

    private static function parseHeaders(string $raw): array
    {
        $headers = [];

        foreach (explode("\r\n", $raw) as $line) {
            $pos = strpos($line, ':');
            if ($pos !== false) {
                $headers[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
            }
        }

        return $headers;
    }

    // Assign into the bag, supporting simple `name` and array `name[]` keys.
    private static function assign(array &$bag, string $name, mixed $value): void
    {
        if (str_ends_with($name, '[]')) {
            $bag[substr($name, 0, -2)][] = $value;
        } else {
            $bag[$name] = $value;
        }
    }
}
