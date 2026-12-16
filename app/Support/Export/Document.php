<?php

namespace App\Support\Export;

/** What goes into a download, independent of the file format. */
final class Document
{
    /**
     * @param  list<Section>  $sections
     * @param  array<string, string>  $details  label => value, shown under the title
     */
    public function __construct(
        public readonly string $title,
        public readonly array $sections,
        public readonly string $generatedBy,
        public readonly array $details = [],
    ) {}

    public function generated(): string
    {
        return now(config('app.org_timezone'))->format('j M Y, H:i')." by {$this->generatedBy}";
    }

    /** The widest table decides whether the page is turned on its side. */
    public function isWide(): bool
    {
        return max([0, ...array_map(fn (Section $s) => count($s->columns), $this->sections)]) > 6;
    }
}
