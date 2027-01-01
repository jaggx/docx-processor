<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal\Document;

use Dom\Element;

/**
 * Content that takes the place of a Placeholder and cannot be inside a paragraph, such as a list or a table.
 *
 * @internal
 */
interface InsertedContent
{
    /**
     * Creates the content for one Placeholder.
     *
     * @param Element $paragraph the paragraph of the Placeholder
     * @param Element $place the run of the Placeholder, with its formatting and without content
     * @return non-empty-list<Element> paragraphs or tables that are not yet in the document
     */
    public function create(Element $paragraph, Element $place): array;
}
