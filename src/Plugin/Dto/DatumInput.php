<?php

declare(strict_types=1);

namespace App\Plugin\Dto;

/**
 * Full description of a Datum that a plugin passes to a writer: it creates the datum or replaces the existing one with the same label.
 */
final readonly class DatumInput
{
    public function __construct(
        public string $label,
        public string $type,
        public ?string $value = null,
        public ?string $currency = null,
    ) {
    }
}
