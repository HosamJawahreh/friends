<?php

namespace App\Support;

interface MovieSourceProvider
{
    public function providerId(): string;

    /** @return list<array<string, mixed>> */
    public function search(string $query): array;

    /** @param array<string, mixed> $selection @return array<string, mixed> */
    public function resolveDownload(array $selection, string $sourceUrl, MediaResponseUrlValidator $validator, ?int $importId = null): array;
}
