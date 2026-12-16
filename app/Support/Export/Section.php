<?php

namespace App\Support\Export;

/** One block of a downloadable document: a table, a list of facts, prose or signature lines. */
final class Section
{
    /**
     * @param  array<string, string>  $columns  key => heading
     * @param  iterable<array<string, mixed>>  $rows
     */
    private function __construct(
        public readonly string $kind,
        public readonly string $heading,
        public readonly array $columns = [],
        public readonly iterable $rows = [],
        public readonly array $facts = [],
        public readonly string $text = '',
    ) {}

    public static function table(string $heading, array $columns, iterable $rows): self
    {
        return new self('table', $heading, columns: $columns, rows: $rows);
    }

    /** @param array<string, mixed> $facts label => value */
    public static function facts(string $heading, array $facts): self
    {
        return new self('facts', $heading, facts: $facts);
    }

    public static function text(string $heading, ?string $text): self
    {
        return new self('text', $heading, text: trim((string) $text) ?: 'Nothing recorded.');
    }

    /** @param list<string> $parties who signs */
    public static function signatures(array $parties): self
    {
        return new self('signatures', 'Signatures', facts: $parties);
    }
}
