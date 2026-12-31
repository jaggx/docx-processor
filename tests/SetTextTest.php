<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Template;

it('replaces every occurrence in the body, headers and footers', function (): void {
    $output = fill(fixture('text.docx'), ['customer' => 'Acme', 'header-text' => 'Top', 'in_cell' => 'Boxed']);

    expect(readPart($output))
        ->toContain('Dear Acme,', 'Acme appears twice, Acme indeed.', 'Boxed')
        ->and(readPart($output))->not()->toContain('${customer}')
        ->and(readPart($output, 'word/header1.xml'))->toContain('Header Top')
        ->and(readPart($output, 'word/footer1.xml'))->toContain('Footer Acme');
});

it('fills the headers of every section', function (): void {
    $output = fill(fixture('sections.docx'), ['h1' => 'One', 'h2' => 'Two']);

    expect(readPart($output, 'word/header1.xml'))->toContain('First header One')
        ->and(readPart($output, 'word/header2.xml'))->toContain('Second header Two');
});

it('fills links, content controls, bookmarks and tracked insertions', function (string $name): void {
    $output = fill(fixture('word-markup.docx'), [$name => 'Filled']);

    expect(readPart($output))->toContain('Filled')
        ->and(readPart($output))->not()->toContain('${' . $name . '}');
})->with(['bookmarked', 'link', 'inserted', 'in_control', 'cell']);

it('leaves tracked deletions alone', function (string $body): void {
    expect(fillBody($body, 'X'))->toBe($body);
})->with([
    'deleted' => '<w:p><w:del w:id="1" w:author="A"><w:r><w:delText>${a}</w:delText></w:r></w:del></w:p>',
    'moved away' => '<w:p><w:moveFrom w:id="1" w:author="A"><w:r><w:t>${a}</w:t></w:r></w:moveFrom></w:p>',
]);

it('leaves text boxes alone and fills the paragraph around them', function (): void {
    $box = '<w:r><w:pict><v:shape xmlns:v="urn:schemas-microsoft-com:vml"><v:textbox><w:txbxContent>'
        . '<w:p><w:r><w:t>${a}</w:t></w:r></w:p></w:txbxContent></v:textbox></v:shape></w:pict></w:r>';

    expect(fillBody('<w:p>' . $box . '<w:r><w:t>${a}</w:t></w:r></w:p>', 'X'))
        ->toBe('<w:p>' . $box . '<w:r><w:t xml:space="preserve">X</w:t></w:r></w:p>');
});

it('uses the formatting of the run in which a split placeholder starts', function (): void {
    $body = '<w:p><w:r><w:t>Total: </w:t></w:r><w:r><w:rPr><w:b/></w:rPr><w:t>$</w:t></w:r>'
        . '<w:proofErr w:type="spellStart"/><w:r><w:t>{</w:t></w:r>'
        . '<w:r><w:rPr><w:i/></w:rPr><w:t>a} due</w:t></w:r></w:p>';

    expect(fillBody($body, '5'))->toBe(
        '<w:p><w:r><w:t>Total: </w:t></w:r><w:r><w:rPr><w:b/></w:rPr><w:t xml:space="preserve">5</w:t></w:r>'
        . '<w:proofErr w:type="spellStart"/>'
        . '<w:r><w:rPr><w:i/></w:rPr><w:t xml:space="preserve"> due</w:t></w:r></w:p>'
    );
});

it('fills adjacent placeholders that share runs', function (): void {
    $body = '<w:p><w:r><w:t>${a</w:t></w:r><w:r><w:t>}${</w:t></w:r><w:r><w:t>a}${a}</w:t></w:r></w:p>';

    expect(strip_tags(fillBody($body, 'é')))->toBe('ééé');
});

it('does not join text across a tab or a paragraph', function (string $body): void {
    expect(fillBody($body, 'X'))->toBe($body);
})->with([
    'tab' => '<w:p><w:r><w:t>${a</w:t><w:tab/><w:t>}</w:t></w:r></w:p>',
    'paragraph' => '<w:p><w:r><w:t>${a</w:t></w:r></w:p><w:p><w:r><w:t>}</w:t></w:r></w:p>',
]);

it('writes line breaks and tabs in the same run', function (): void {
    expect(fillBody('<w:p><w:r><w:rPr><w:b/></w:rPr><w:t>[${a}]</w:t></w:r></w:p>', "1\n2\r\n3\t4"))->toBe(
        '<w:p><w:r><w:rPr><w:b/></w:rPr><w:t xml:space="preserve">[1</w:t><w:br/>'
        . '<w:t xml:space="preserve">2</w:t><w:br/><w:t xml:space="preserve">3</w:t><w:tab/>'
        . '<w:t xml:space="preserve">4]</w:t></w:r></w:p>'
    );
});

it('keeps the order when several values in one run have line breaks', function (): void {
    expect(fillBody('<w:p><w:r><w:t>${a}-${a}</w:t></w:r></w:p>', "1\n2"))->toBe(
        '<w:p><w:r><w:t xml:space="preserve">1</w:t><w:br/><w:t xml:space="preserve">2-1</w:t><w:br/>'
        . '<w:t xml:space="preserve">2</w:t></w:r></w:p>'
    );
});

it('treats the value as literal text', function (): void {
    $value = '<w:b/> & "Sons" &amp; $1 \\1';

    $xml = fillBody('<w:p><w:r><w:t>${a}</w:t></w:r></w:p>', $value);

    expect(html_entity_decode(strip_tags($xml), ENT_XML1))->toBe($value);
});

it('drops characters that XML forbids', function (): void {
    expect(strip_tags(fillBody('<w:p><w:r><w:t>${a}</w:t></w:r></w:p>', "a\u{0}b\u{B}c\u{FFFF}d😀")))->toBe('abcd😀');
});

it('marks bytes that are not UTF-8 instead of failing', function (): void {
    expect(strip_tags(fillBody('<w:p><w:r><w:t>${a}</w:t></w:r></w:p>', "caf\xE9")))->toBe("caf\u{FFFD}");
});

it('keeps the paragraph when the value is empty', function (): void {
    expect(fillBody('<w:p><w:pPr><w:jc w:val="right"/></w:pPr><w:r><w:t>${a}</w:t></w:r></w:p>', ''))
        ->toBe('<w:p><w:pPr><w:jc w:val="right"/></w:pPr><w:r/></w:p>');
});

it('does not scan its own output, but later calls can fill it', function (): void {
    $template = docxWithBody('<w:p><w:r><w:t>${a}</w:t></w:r></w:p>');

    expect(readPart(fill($template, ['a' => '${a}${b}'])))->toContain('>${a}${b}<')
        ->and(readPart(fill($template, ['a' => '${a}${b}', 'b' => 'B'])))->toContain('>${a}B<');
});

it('accepts letters, digits, separators and clone indexes in names', function (string $name): void {
    $body = '<w:p><w:r><w:t>${' . $name . '}</w:t></w:r></w:p>';

    expect(strip_tags(fillBody($body, 'X', $name)))->toBe('X');
})->with(['due.date', 'header-text', 'in_cell', 'A1', 'größe', 'name#1', 'name#1#2']);

it('ignores names that are unknown or not valid', function (string $name): void {
    $output = fill(fixture('text.docx'), [$name => 'X']);

    expect(file_get_contents($output))->toBe(file_get_contents(fixture('text.docx')));
})->with(['unknown', 'Customer', 'first name', '', 'open', "customer\n", '/customer']);

it('can be edited further after saving', function (): void {
    $directory = temporaryDirectory();
    $template = docxWithBody('<w:p><w:r><w:t>${a} ${b}</w:t></w:r></w:p>');

    Template::open($template)
        ->setText('a', 'A')
        ->saveAs($directory . '/one.docx')
        ->setText('b', 'B')
        ->saveAs($directory . '/two.docx');

    expectValidChanges($template, $directory . '/one.docx');
    expectValidChanges($template, $directory . '/two.docx');
    expect(readPart($directory . '/one.docx'))->toContain('A ${b}')
        ->and(readPart($directory . '/two.docx'))->toContain('A B')
        ->and(scandir($directory))->toBe(['.', '..', 'one.docx', 'two.docx']);
});

it('leaves the template and the other parts as they were', function (): void {
    $before = file_get_contents(fixture('text.docx'));

    $output = fill(fixture('text.docx'), ['total' => '5']);

    expect(file_get_contents(fixture('text.docx')))->toBe($before)
        ->and(readPart($output, 'word/styles.xml'))->toBe(readPart(fixture('text.docx'), 'word/styles.xml'))
        ->and(readPart($output, 'word/header1.xml'))->toBe(readPart(fixture('text.docx'), 'word/header1.xml'));
});

it('finds a main part that is only declared by its extension', function (): void {
    $types = '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/vnd.openxmlformats-officedocument'
        . '.wordprocessingml.document.main+xml"/></Types>';

    expect(readPart(fill(docxWithParts(['[Content_Types].xml' => $types]), ['text' => 'X'])))->toContain('Only X,');
});

it('keeps a line end in the text of the template after a line break', function (): void {
    expect(fillBody(paragraph("\${a}\n"), "1\n"))
        ->toBe('<w:p><w:r><w:t xml:space="preserve">1</w:t><w:br/><w:t xml:space="preserve">' . "\n</w:t></w:r></w:p>");
});
