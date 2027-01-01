<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Content\RichText;
use Jaggx\DocxProcessor\Template;

it('fills several names in the body, headers and footers', function (): void {
    $document = Template::open(fixture('text.docx'))
        ->setMultipleText(['customer' => 'Acme', 'header-text' => 'Top', 'in_cell' => 'Boxed']);
    $output = save($document, fixture('text.docx'));

    expect(readPart($output))->toContain('Acme appears twice, Acme indeed.', 'Boxed')
        ->and(readPart($output, 'word/header1.xml'))->toContain('Header Top')
        ->and(readPart($output, 'word/footer1.xml'))->toContain('Footer Acme');
});

it('mixes plain and rich text in one run', function (): void {
    $values = ['a' => 'A', 'b' => RichText::create()->add('B', bold: true), 'c' => "C\n"];

    expect(fillAtOnce(paragraph('1${a}2${b}${c}3'), $values))->toBe(
        '<w:p><w:r><w:t xml:space="preserve">1A2</w:t></w:r>'
        . '<w:r><w:rPr><w:b/><w:bCs/></w:rPr><w:t xml:space="preserve">B</w:t></w:r>'
        . '<w:r><w:t xml:space="preserve">C</w:t><w:br/><w:t xml:space="preserve">3</w:t></w:r></w:p>'
    );
});

it('fills different names that share runs', function (): void {
    $body = '<w:p><w:r><w:t>${a</w:t></w:r><w:r><w:t>}${</w:t></w:r><w:r><w:t>b}${c}</w:t></w:r></w:p>';

    expect(strip_tags(fillAtOnce($body, ['a' => 'é', 'b' => '', 'c' => 'ü'])))->toBe('éü');
});

it('does not fill names inside the values, whatever their order', function (): void {
    $body = paragraph('${a} ${b}') . paragraph('${b} ${a}');

    expect(strip_tags(fillAtOnce($body, ['a' => '${b}', 'b' => 'B'])))->toBe('${b} BB ${b}')
        ->and(strip_tags(fillAtOnce($body, ['b' => 'B', 'a' => '${b}'])))->toBe('${b} BB ${b}');
});

it('fills names that PHP turns into integer keys', function (): void {
    expect(strip_tags(fillAtOnce(paragraph('${1} ${20}'), ['1' => 'one', '20' => 'twenty'])))->toBe('one twenty');
});

it('fills the known names and ignores the others', function (): void {
    $values = ['unknown' => 'X', 'first name' => 'X', '' => 'X', '/a' => 'X', 'b' => 'B'];

    expect(strip_tags(fillAtOnce(paragraph('${a} ${first name} ${} ${/a} ${b}'), $values)))
        ->toBe('${a} ${first name} ${} ${/a} B');
});

it('changes nothing without values', function (): void {
    $output = save(Template::open(fixture('text.docx'))->setMultipleText([]), fixture('text.docx'));

    expect(file_get_contents($output))->toBe(file_get_contents(fixture('text.docx')));
});

it('does not fill the opening markers of blocks', function (): void {
    $body = paragraph('${a}') . paragraph('${b}') . paragraph('${a} ${b} ${c}') . paragraph('${/b}')
        . paragraph('${/a}') . paragraph('${c}') . paragraph('${a}');

    expect(strip_tags(str_replace('</w:p>', "\n", fillAtOnce($body, ['a' => 'A', 'b' => 'B', 'c' => 'C']))))
        ->toBe("\${a}\n\${b}\nA B C\n\${/b}\n\${/a}\nC\nA\n");
});
