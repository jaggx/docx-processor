<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Content\Image;
use Jaggx\DocxProcessor\Content\RichText;
use Jaggx\DocxProcessor\Exception\InvalidArgument;
use Jaggx\DocxProcessor\Template;

it('puts a link in the formatting of the placeholder between the text', function (): void {
    $body = '<w:p><w:r><w:rPr><w:i/></w:rPr><w:t>See ${a}.</w:t></w:r></w:p>';

    expect(preg_replace('~<w:hyperlink [^>]*r:id="link-\w+">~', '<w:hyperlink>', fillBody($body, siteLink())))->toBe(
        '<w:p><w:r><w:rPr><w:i/></w:rPr><w:t xml:space="preserve">See </w:t></w:r>'
        . '<w:hyperlink><w:r><w:rPr><w:i/></w:rPr><w:t xml:space="preserve">X</w:t></w:r></w:hyperlink>'
        . '<w:r><w:rPr><w:i/></w:rPr><w:t xml:space="preserve">.</w:t></w:r></w:p>'
    );
});

it('adds no formatting to a link without the style and options', function (): void {
    expect(fillBody(paragraph('${a}'), siteLink()))->not->toContain('<w:rPr>');
});

it('formats a link with the options', function (): void {
    $value = RichText::create()->addLink(
        'X',
        'https://example.com',
        bold: true,
        italic: true,
        underline: true,
        color: '0563C1',
        size: 12,
    );

    expect(formatRun('', $value))->toBe(
        '<w:b/><w:bCs/><w:i/><w:iCs/><w:color w:val="0563C1"/>'
        . '<w:sz w:val="24"/><w:szCs w:val="24"/><w:u w:val="single"/>'
    );
});

it('uses the link style of the template', function (string $properties, string $expected): void {
    $body = '<w:p><w:r>' . $properties . '<w:t>${a}</w:t></w:r></w:p>';
    $template = docxWithStyles(
        '<w:style w:type="paragraph" w:styleId="P"><w:name w:val="Hyperlink"/></w:style>'
        . '<w:style w:type="character" w:styleId="Lien"><w:name w:val="Hyperlink"/></w:style>',
        ['word/document.xml' => documentXml($body)],
    );

    expect(readPart(fill($template, ['a' => siteLink()])))->toContain('<w:r>' . $expected . '<w:t ');
})->with([
    'plain' => ['', '<w:rPr><w:rStyle w:val="Lien"/></w:rPr>'],
    'formatting of the placeholder' => [
        '<w:rPr><w:color w:val="808080"/></w:rPr>',
        '<w:rPr><w:rStyle w:val="Lien"/><w:color w:val="808080"/></w:rPr>',
    ],
    'style of the placeholder' => [
        '<w:rPr><w:rStyle w:val="Emphasis"/></w:rPr>',
        '<w:rPr><w:rStyle w:val="Emphasis"/></w:rPr>',
    ],
]);

it('stores each address once', function (): void {
    $template = docxWithBody(paragraph('${a} ${a} ${b}'));
    $document = Template::open($template)->setMultipleText([
        'a' => siteLink('1')->addLink('2', 'https://example.com'),
        'b' => siteLink('3', 'https://example.com/?a=1&b=2#c'),
    ]);
    $output = save($document, $template);

    $targets = linkTargets($output);
    preg_match_all('~r:id="([^"]*)"~', readPart($output), $ids);

    expect(array_map(static fn (string $id): string => $targets[$id] ?? '', $ids[1]))->toBe([
        'https://example.com',
        'https://example.com',
        'https://example.com',
        'https://example.com',
        'https://example.com/?a=1&b=2#c',
    ])->and($targets)->toHaveCount(2);
});

it('stores only the addresses that are still in the document', function (): void {
    $template = docxWithBody(paragraph('${b}') . paragraph('${a}') . paragraph('${/b}'));
    $document = Template::open($template)->setText('a', siteLink());

    expect(linkTargets(save($document, $template)))->toHaveCount(1)
        ->and(linkTargets(save($document->removeBlock('b'), $template)))->toBe([]);
});

it('adds links to an earlier output', function (): void {
    $template = docxWithBody(paragraph('${a} ${b}'));
    $first = fill($template, ['a' => siteLink()]);
    $second = fill($first, ['b' => siteLink()->addLink('2', 'mailto:a@example.com')]);

    expect(array_values(linkTargets($second)))->toBe(['https://example.com', 'mailto:a@example.com']);
});

it('stores a link next to an image', function (): void {
    $template = docxWithBody(paragraph('${a} ${b}'));
    $document = Template::open($template)->setText('a', siteLink())->setImage('b', Image::fromBytes(png()));
    $output = save($document, $template);

    expect(linkTargets($output))->toHaveCount(1)
        ->and(readPart($output, 'word/_rels/document.xml.rels'))->toContain('relationships/image')
        ->and(readPart($output, '[Content_Types].xml'))->toContain('image/png');
});

it('puts a link in a header', function (): void {
    $header = '<w:hdr xmlns:w="' . WORD . '">' . paragraph('${a}') . '</w:hdr>';
    $output = fill(docxWithHeader($header), ['a' => siteLink()]);

    expect(linkTargets($output, 'word/_rels/header1.xml.rels'))->toHaveCount(1)
        ->and(linkTargets($output))->toBe([]);
});

it('puts links in lists, tables and text boxes', function (string $body, Closure $edit): void {
    $template = docxWithBody($body);
    $document = Template::open($template);
    $edit($document);
    $output = save($document, $template);

    expect(linkOutline(readPart($output)))->toContain('[X]')
        ->and(linkTargets($output))->toHaveCount(1);
})->with([
    'bullet list' => [paragraph('${a}'), bullets([siteLink()])],
    'table' => [
        paragraph('${a}'),
        static fn (Template $document): Template => $document->insertTable('a', [[siteLink()]]),
    ],
    'text box' => [
        '<w:p>' . textBox(paragraph('${a}')) . '</w:p>',
        static fn (Template $document): Template => $document->setText('a', siteLink()),
    ],
]);

it('splits a link of the template around a new one', function (string $text, RichText $value, string $expected): void {
    $body = '<w:p><w:hyperlink w:anchor="Intro">' . $text . '</w:hyperlink><w:r><w:t>!</w:t></w:r></w:p>';

    expect(linkOutline(fillBody($body, $value)))->toBe($expected);
})->with([
    'text on both sides' => ['<w:r><w:t>1 ${a} 2</w:t></w:r>', siteLink(), "[1 ][X][ 2]!\n"],
    'nothing around it' => ['<w:r><w:t>${a}</w:t></w:r>', siteLink(), "[X]!\n"],
    'text in the value' => [
        '<w:r><w:t>1${a}2</w:t></w:r>',
        RichText::create()
            ->add('3')
            ->addLink('X', 'https://example.com')
            ->add('4')
            ->addLink('Y', 'https://example.com'),
        "[13][X][4][Y][2]!\n",
    ],
    'paragraph break' => [
        '<w:r><w:t>1${a}2</w:t></w:r>',
        siteLink()->addParagraphBreak()->addLink('Y', 'https://example.com'),
        "[1][X]\n[Y][2]!\n",
    ],
    'content control' => [
        '<w:sdt><w:sdtContent><w:r><w:t>1${a}2</w:t></w:r></w:sdtContent></w:sdt>',
        siteLink(),
        "[1][X][2]!\n",
    ],
]);

it('keeps a link of the template around a text box with a new one', function (): void {
    $body = '<w:p><w:hyperlink w:anchor="Intro">' . textBox(paragraph('${a}')) . '</w:hyperlink></w:p>';

    expect(linkOutline(fillBody($body, siteLink())))->toBe("[[X]\n[X]\n]\n");
});

it('moves a link out of a tracked insertion, which cannot contain one', function (): void {
    $body = '<w:p><w:ins w:id="1" w:author="A"><w:r><w:t>1${a}2</w:t></w:r></w:ins></w:p>';

    expect(linkOutline(fillBody($body, siteLink())))->toBe("1[X]2\n");
});

it('fills a placeholder in the text of a link', function (): void {
    $xml = editBody(paragraph('${a}'), static fn (Template $document): Template => $document
        ->setText('a', siteLink('to ${b}'))
        ->setText('b', 'X'));

    expect(linkOutline($xml))->toBe("[to X]\n");
});

it('adds nothing for a link without text', function (): void {
    expect(fillBody(paragraph('1${a}'), siteLink('')))->toBe(fillBody(paragraph('1${a}'), ''));
});

it('accepts an address', function (string $url, ?string $expected = null): void {
    $output = fill(docxWithBody(paragraph('${a}')), ['a' => siteLink('X', $url)]);

    expect(array_values(linkTargets($output)))->toBe([$expected ?? $url]);
})->with([
    ['https://user:pw@example.com:8080/a/b;c?d=e/f?&g=%20#h?i'],
    ['HTTP://localhost'],
    ['http://[::1]:80/'],
    ['mailto:a@example.com?subject=Hi'],
    ['mailto:?subject=Hi'],
    ['tel:+31-20-1234567'],
    ['file:///C:/a.txt'],
    ['https://example.com/a b', 'https://example.com/a%20b'],
    ['https://example.com/é', 'https://example.com/%C3%A9'],
]);

it('rejects an address that is not possible', function (string $url): void {
    expect(static fn (): RichText => RichText::create()->addLink('', $url))->toThrow(InvalidArgument::class);
})->with([
    'empty' => [''],
    'no scheme' => ['www.example.com'],
    'relative' => ['/a'],
    'only a fragment' => ['#a'],
    'only a scheme' => ['mailto:'],
    'no host' => ['https://'],
    'no slashes' => ['https:example.com'],
    'invalid port' => ['https://example.com:a'],
    'space in front' => [' https://example.com'],
    'line end' => ["https://example.com\n"],
    'control character' => ["https://example.com/\t"],
    'percent sign' => ['https://example.com/100%'],
    'forbidden character' => ['https://example.com/<a>'],
    'two fragments' => ['https://example.com/#a#b'],
    'Windows path' => ['C:\a.txt'],
    'Windows path with slashes' => ['C:/a.txt'],
]);
