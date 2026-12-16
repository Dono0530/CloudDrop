<?php
declare(strict_types=1);

/** Single HTTP byte range, with inclusive offsets into the plaintext file. */
final class HttpByteRange
{
    private function __construct(
        public readonly int $start,
        public readonly int $end,
        private readonly int $size,
        private readonly bool $partial
    ) {}

    public static function parse(string $header, int $size): ?self
    {
        $header = trim($header);
        if ($header === '') return new self(0, $size - 1, $size, false);
        if ($size <= 0 || !preg_match('/^bytes=(\d*)-(\d*)$/D', $header, $match)) return null;

        $end = $size - 1;
        if ($match[1] === '') {
            $suffix = (int)$match[2];
            if ($suffix <= 0) return null;
            $start = max(0, $size - $suffix);
        } else {
            $start = (int)$match[1];
            if ($match[2] !== '') $end = min($end, (int)$match[2]);
        }
        return $start <= $end ? new self($start, $end, $size, true) : null;
    }

    public static function fromRequest(int $size): self
    {
        $range = self::parse((string)($_SERVER['HTTP_RANGE'] ?? ''), $size);
        if ($range !== null) return $range;

        http_response_code(416);
        header("Content-Range: bytes */$size");
        header('Content-Length: 0');
        exit;
    }

    public function length(): int
    {
        return $this->end - $this->start + 1;
    }

    public function sendHeaders(): void
    {
        if ($this->partial) {
            http_response_code(206);
            header("Content-Range: bytes {$this->start}-{$this->end}/{$this->size}");
        }
        header('Accept-Ranges: bytes');
        header('Content-Length: ' . $this->length());
    }
}
