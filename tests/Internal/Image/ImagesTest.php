<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Content\Image;
use Jaggx\DocxProcessor\Template;

it('stores an image once for each part that has it', function (): void {
    $header = '<w:hdr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
        . paragraph('${a}') . '</w:hdr>';
    $body = readPart(docxWithBody(paragraph('${a} ${b}')));
    $template = docxWithContentType('/word/header1.xml', 'header', [
        'word/header1.xml' => $header,
        'word/document.xml' => $body,
    ]);
    $document = Template::open($template)
        ->setImage('a', Image::fromString(png()))
        ->setImage('b', Image::fromBase64(base64_encode(png())));
    $output = save($document, $template);
    $files = mediaFiles($output);
    $target = 'Target="' . substr($files[0] ?? '', strlen('word/')) . '"';

    expect($files)->toHaveCount(1)
        ->and(readPart($output, $files[0]))->toBe(png())
        ->and(substr_count(readPart($output, 'word/_rels/document.xml.rels'), $target))->toBe(1)
        ->and(substr_count(readPart($output, 'word/_rels/header1.xml.rels'), $target))->toBe(1)
        ->and(substr_count(readPart($output, '[Content_Types].xml'), 'ContentType="image/png"'))->toBe(1);
});

it('connects the image to its relationship', function (): void {
    $template = docxWithBody(paragraph('${a}'));
    $output = save(Template::open($template)->setImage('a', Image::fromString(png())), $template);
    preg_match('~r:embed="([^"]+)"~', readPart($output), $match);

    expect(readPart($output, 'word/_rels/document.xml.rels'))->toContain('Id="' . ($match[1] ?? '?') . '"');
});

it('keeps the image in the clones of a block', function (): void {
    $template = docxWithBody(paragraph('${b}') . paragraph('${a}') . paragraph('${/b}'));
    $document = Template::open($template)->setImage('a', Image::fromString(png()))->cloneBlock('b', 3);
    $output = save($document, $template);
    preg_match_all('~<wp:docPr id="(\d+)"~', readPart($output), $ids);

    expect($ids[1])->toBe(['1', '2', '3'])->and(mediaFiles($output))->toHaveCount(1);
});

it('leaves out images that were removed again, also in a later save', function (): void {
    $template = docxWithBody(paragraph('${b}') . paragraph('${a}') . paragraph('${/b}') . paragraph('x'));
    $document = Template::open($template)->setImage('a', Image::fromString(png()));

    expect(mediaFiles(save($document, $template)))->toHaveCount(1);

    $output = save($document->removeBlock('b'), $template);

    expect(mediaFiles($output))->toBe([])
        ->and(readPart($output, 'word/_rels/document.xml.rels'))->not->toContain('image')
        ->and(readPart($output, '[Content_Types].xml'))->not->toContain('image/png');
});

it('adds an image to an output that already has it', function (): void {
    $template = docxWithBody(paragraph('${a} ${b}'));
    $image = Image::fromString(png());
    $first = save(Template::open($template)->setImage('a', $image), $template);
    $second = save(Template::open($first)->setImage('b', $image), $first);

    expect(mediaFiles($second))->toHaveCount(1)
        ->and(substr_count(readPart($second, 'word/_rels/document.xml.rels'), 'Id="image-'))->toBe(1)
        ->and(readPart($second))->toContain('id="2"');
});

it('can be combined with a list that adds a part', function (): void {
    $template = docxWithBody(paragraph('${a}') . paragraph('${b}'));
    $document = Template::open($template)
        ->insertBulletList('b', ['1'])
        ->setImage('a', Image::fromString(png()));
    $output = save($document, $template);

    expect(readPart($output, 'word/_rels/document.xml.rels'))
        ->toContain('relationships/numbering', 'relationships/image')
        ->and(readPart($output, '[Content_Types].xml'))->toContain('numbering+xml', 'image/png');
});

it('overrides a content type that the template has for the extension', function (): void {
    $types = readPart(fixture('minimal.docx'), '[Content_Types].xml');
    $default = '<Default Extension="PNG" ContentType="image/x-other"/>';
    $template = docxWithParts([
        '[Content_Types].xml' => (string) preg_replace('~<Default~', $default . '<Default', $types, 1),
        'word/document.xml' => readPart(docxWithBody(paragraph('${a}'))),
    ]);
    $output = save(Template::open($template)->setImage('a', Image::fromString(png())), $template);

    expect(readPart($output, '[Content_Types].xml'))
        ->toContain($default, 'PartName="/' . (mediaFiles($output)[0] ?? '?') . '" ContentType="image/png"');
});

it('makes an exact line spacing a minimum', function (string $properties, string $expected): void {
    $styles = '<w:style w:type="paragraph" w:default="1" w:styleId="N"><w:pPr>'
        . '<w:spacing w:line="300" w:lineRule="exact"/></w:pPr></w:style>'
        . '<w:style w:type="paragraph" w:styleId="S"><w:pPr><w:spacing w:line="300" w:lineRule="auto"/></w:pPr>'
        . '</w:style>';
    $paragraph = '<w:p><w:pPr>' . $properties . '</w:pPr><w:r><w:t>${a}</w:t></w:r></w:p>';
    $template = docxWithStyles($styles, ['word/document.xml' => readPart(docxWithBody($paragraph))]);
    $output = save(Template::open($template)->setImage('a', Image::fromString(png())), $template);

    expect(contents(readPart($output), 'pPr'))->toBe([$expected]);
})->with([
    'own' => ['<w:spacing w:line="200" w:lineRule="exact"/>', '<w:spacing w:line="200" w:lineRule="atLeast"/>'],
    'default style' => ['<w:jc w:val="center"/>',
        '<w:spacing w:line="300" w:lineRule="atLeast"/><w:jc w:val="center"/>'],
    'partly own' => ['<w:spacing w:after="0"/>',
        '<w:spacing w:after="0" w:line="300" w:lineRule="atLeast"/>'],
    'not exact' => ['<w:spacing w:line="200"/>', '<w:spacing w:line="200"/>'],
    'style that is not exact' => ['<w:pStyle w:val="S"/>', '<w:pStyle w:val="S"/>'],
]);
