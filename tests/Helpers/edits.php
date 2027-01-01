<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Content\Cell;
use Jaggx\DocxProcessor\Content\Image;
use Jaggx\DocxProcessor\Content\RichText;
use Jaggx\DocxProcessor\Content\Table;
use Jaggx\DocxProcessor\Template;

/**
 * Saves the document, checks the parts that differ from the template and returns the path.
 */
function save(Template $document, string $template): string
{
    $output = temporaryDirectory() . '/out.docx';
    $document->saveAs($output);

    expectValidChanges($template, $output);

    return $output;
}

/**
 * @param array<string, string|RichText> $values
 */
function fill(string $template, array $values): string
{
    $document = Template::open($template);

    foreach ($values as $name => $value) {
        $document->setText($name, $value);
    }

    return save($document, $template);
}

/**
 * @param Closure(Template): mixed $edit
 */
function editBody(string $body, Closure $edit): string
{
    $template = docxWithBody($body);
    $document = Template::open($template);
    $edit($document);
    $xml = readPart(save($document, $template));

    return (string) preg_replace('~^.*<w:body>|<w:sectPr(?!.*<w:sectPr).*$~s', '', $xml);
}

function fillBody(string $body, string|RichText $value, string $name = 'a'): string
{
    return editBody($body, static fn (Template $document): Template => $document->setText($name, $value));
}

/**
 * @param array<string|RichText> $values
 */
function fillAtOnce(string $body, array $values): string
{
    return editBody($body, static fn (Template $document): Template => $document->setMultipleText($values));
}

function formatRun(string $properties, RichText $value): string
{
    $body = '<w:p><w:r><w:rPr>' . $properties . '</w:rPr><w:t>${a}</w:t></w:r></w:p>';

    return (string) preg_replace('~^.*?<w:rPr>|</w:rPr>.*$~s', '', fillBody($body, $value));
}

/**
 * @param list<string|RichText> $items
 * @return Closure(Template): Template
 */
function bullets(array $items = ['1', '2']): Closure
{
    return static fn (Template $document): Template => $document->insertBulletList('a', $items);
}

/**
 * @param Table|array<array<string|RichText|Cell>> $table
 */
function insertTable(Table|array $table, string $body = '<w:p><w:r><w:t>${a}</w:t></w:r></w:p>'): string
{
    return editBody($body, static fn (Template $document): Template => $document->insertTable('a', $table));
}

function imageBody(Image $image, string $body = '<w:p><w:r><w:t>${a}</w:t></w:r></w:p>'): string
{
    return editBody($body, static fn (Template $document): Template => $document->setImage('a', $image));
}
