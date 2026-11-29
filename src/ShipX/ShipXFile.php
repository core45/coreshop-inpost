<?php

declare(strict_types=1);

namespace Core45\InPost\ShipX;

/**
 * A file ShipX returned (a label), with the content type it declared.
 */
final readonly class ShipXFile
{
    public function __construct(
        public string $content,
        public ?string $contentType,
    ) {}
}
