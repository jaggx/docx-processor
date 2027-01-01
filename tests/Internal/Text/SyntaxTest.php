<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Exception\InvalidArgument;
use Jaggx\DocxProcessor\Template;

it('fills placeholders between custom delimiters', function (string $opening, string $closing): void {
    $body = paragraph(htmlspecialchars("A {$opening}a{$closing}{$opening}b{$closing} Z"));
    $template = docxWithBody($body);
    $document = Template::open($template, openingDelimiter: $opening, closingDelimiter: $closing);

    expect($document->placeholders())->toBe(['a', 'b'])
        ->and(readPart(save($document->setMultipleText(['a' => '1', 'b' => '2']), $template)))->toContain('>A 12 Z<');
})->with([
    'double' => ['{{', '}}'],
    'single' => ['[', ']'],
    'identical' => ['%', '%'],
    'not ASCII' => ['«', '»'],
    'XML' => ['<<', '>>'],
    'quotes' => ['"', "'"],
    'regex' => ['~(*', '*)~'],
    'with spaces' => ['{{ ', ' }}'],
]);

it('handles blocks with a custom syntax', function (string $opening, string $closing, string $prefix): void {
    $marker = static fn (string $name): string => paragraph(htmlspecialchars($opening . $name . $closing));
    $template = docxWithBody(
        $marker('a') . $marker('b') . $marker('c') . $marker("{$prefix}b") . $marker("{$prefix}a"),
    );
    $document = Template::open($template, $opening, $closing, $prefix);

    expect($document->blocks())->toBe(['a', 'b'])->and($document->placeholders())->toBe(['c']);

    $document->cloneBlock('a', 2, indexed: true)->removeBlock('b#1')->keepBlock('b#2')->setText('c#2', 'In');

    expect(readPart(save($document, $template)))
        ->toMatch('~<w:body><w:p><w:r><w:t[^>]*>In</w:t></w:r></w:p><w:sectPr~');
})->with([
    'default delimiters' => ['${', '}', '\\'],
    'word' => ['{{', '}}', 'end:'],
    'identical delimiters' => ['%', '%', '/'],
    'quotes' => ['"', '"', "'"],
    'not ASCII' => ['«', '»', '¬'],
    'with a space' => ['{{ ', ' }}', 'end '],
]);

it('finds a custom syntax that is split across runs', function (): void {
    $split = static fn (string $text): string => '<w:p>' . implode('', array_map(
        static fn (string $character): string => '<w:r><w:t>' . $character . '</w:t></w:r>',
        str_split($text),
    )) . '</w:p>';
    $template = docxWithBody($split('{{a}}') . $split('{{b}}') . $split('{{end:a}}'));
    $document = Template::open($template, '{{', '}}', 'end:')->cloneBlock('a', 2, indexed: true);

    expect($document->placeholders())->toBe(['b#1', 'b#2']);

    $document->setMultipleText(['b#1' => 'One', 'b#2' => 'Two']);

    expect(strip_tags(readPart(save($document, $template))))->toContain('OneTwo')->not()->toContain('{');
});

it('treats the default syntax as text when another is chosen', function (): void {
    $document = Template::open(
        docxWithBody(paragraph('${a}') . paragraph('{{b}}') . paragraph('{{/b}}')),
        openingDelimiter: '{{',
        closingDelimiter: '}}',
        closingBlockPrefix: '!',
    );

    expect($document->placeholders())->toBe(['b'])->and($document->blocks())->toBe([]);
});

it('uses the default for what is not given', function (): void {
    $template = docxWithBody(paragraph('{a}') . paragraph('{/a}'));

    expect(Template::open($template, openingDelimiter: '{')->blocks())->toBe(['a']);
});

it('rejects delimiters that are not possible', function (string $delimiter): void {
    $missing = __DIR__ . '/missing.docx';

    expect(static fn () => Template::open($missing, openingDelimiter: $delimiter))->toThrow(InvalidArgument::class)
        ->and(static fn () => Template::open($missing, closingDelimiter: $delimiter))
        ->toThrow(InvalidArgument::class);
})->with([
    'empty' => '',
    'spaces' => '  ',
    'tab' => "{\t",
    'line break' => "{\n",
    'not UTF-8' => "{\xFF",
    'letter' => '{é',
    'digit' => '{1',
    'underscore' => '__',
    'dot' => '{.',
    'hyphen' => '<!--',
    'clone index' => '#',
]);

it('rejects closing block prefixes that are not possible', function (string $prefix, string $opening = '${'): void {
    Template::open(__DIR__ . '/missing.docx', openingDelimiter: $opening, closingBlockPrefix: $prefix);
})->with([
    'empty' => [''],
    'spaces' => [' '],
    'line break' => ["/\n"],
    'not UTF-8' => ["\xFF"],
    'part of a name' => ['-'],
    'word' => ['end'],
    'clone index' => ['#'],
    'the opening delimiter' => ['%', '%'],
    'the end of the opening delimiter twice' => ['{{', '{{'],
    'a placeholder after the opening delimiter' => ['/%x', '%'],
])->throws(InvalidArgument::class);
