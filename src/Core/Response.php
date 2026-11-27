<?php
declare(strict_types=1);

namespace LeadOps\Core;

use LeadOps\Security\Sanitizer;

final class Response
{
    private int $status;
    /** @var array<string, string> */
    private array $headers;
    private string $body;
    /** @var callable|null */
    private $streamCallback;

    /**
     * @param array<string, string> $headers
     */
    private function __construct(int $status, array $headers = [], string $body = '', ?callable $streamCallback = null)
    {
        $this->status = $status;
        $this->headers = $headers;
        $this->body = $body;
        $this->streamCallback = $streamCallback;
    }

    /**
     * @param array<string, string> $headers
     */
    public static function html(string $body, int $status = 200, array $headers = []): self
    {
        return new self(
            $status,
            array_merge(['Content-Type' => 'text/html; charset=UTF-8'], $headers),
            $body
        );
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $headers
     */
    public static function json(array $data, int $status = 200, array $headers = []): self
    {
        $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return new self(
            $status,
            array_merge([
                'Content-Type' => 'application/json; charset=UTF-8',
                'Cache-Control' => 'no-store',
            ], $headers),
            $encoded
        );
    }

    /**
     * @param array<string, string> $headers
     */
    public static function redirect(string $location, int $status = 302, array $headers = []): self
    {
        return new self($status, array_merge(['Location' => $location], $headers));
    }

    /**
     * @param list<string> $headerRow
     * @param list<list<scalar|null>> $rows
     */
    public static function csv(string $filename, array $headerRow, array $rows): self
    {
        $safeName = preg_replace('/[^A-Za-z0-9_.-]/', '_', $filename) ?: 'export.csv';
        return new self(200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $safeName . '"',
            'Cache-Control' => 'no-store',
        ], '', static function () use ($headerRow, $rows): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, array_map(static fn (string $v): string => Sanitizer::csvCell($v), $headerRow));
            foreach ($rows as $row) {
                $safeRow = array_map(static fn ($v): string => Sanitizer::csvCell($v === null ? '' : (string) $v), $row);
                fputcsv($out, $safeRow);
            }
            fclose($out);
        });
    }

    /**
     * @param array<string, string> $headers
     */
    public static function stream(int $status, array $headers, callable $callback): self
    {
        return new self($status, $headers, '', $callback);
    }

    public function withHeader(string $name, string $value): self
    {
        $copy = clone $this;
        $copy->headers[$name] = $value;
        return $copy;
    }

    public function status(): int
    {
        return $this->status;
    }

    /**
     * @return array<string, string>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    public function body(): string
    {
        return $this->body;
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers as $name => $value) {
                header($name . ': ' . $value);
            }
        }
        if ($this->streamCallback !== null) {
            ($this->streamCallback)();
            return;
        }
        echo $this->body;
    }
}
