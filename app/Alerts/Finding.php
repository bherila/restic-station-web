<?php

namespace App\Alerts;

/** What a look at one computer says about one thing that can go wrong. */
final readonly class Finding
{
    /** @param  bool|null  $wrong  null when nothing says that it's better or worse than before */
    public function __construct(
        public string $kind,
        public ?bool $wrong,
        public string $setId = '',
        public string $destinationId = '',
        public ?string $problem = null,
        public ?int $successId = null,
        public ?string $lastSuccessAt = null,
    ) {}

    public function key(): string
    {
        return "$this->kind $this->setId $this->destinationId";
    }
}
