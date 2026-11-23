<?php

declare(strict_types=1);

namespace PhrameCms\Core\Schema;

final readonly class ValidationError
{
    public function __construct(
        public string $path,
        public string $message,
        public ?string $keyword = null,
    ) {}

    /**
     * @return array{path: string, message: string, keyword?: string}
     */
    public function toArray(): array
    {
        $payload = [
            'path' => $this->path,
            'message' => $this->message,
        ];

        if ($this->keyword !== null) {
            $payload['keyword'] = $this->keyword;
        }

        return $payload;
    }
}
